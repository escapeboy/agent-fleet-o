<?php

namespace App\Http\Controllers;

use App\Domain\Approval\Enums\ActionProposalStatus;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Services\PasskeyStepUp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use LaravelWebauthn\Actions\PrepareAssertionData;
use LaravelWebauthn\Events\WebauthnAuthenticate;
use LaravelWebauthn\Services\Webauthn\CredentialAssertionValidator;
use ParagonIE\ConstantTime\Base64;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Throwable;

/**
 * Passkey step-up for approving a high-risk action proposal in the web inbox.
 */
class ApprovalPasskeyConfirmController extends Controller
{
    public function options(Request $request, string $proposal, PrepareAssertionData $prepare): JsonResponse
    {
        $user = $request->user();
        $this->findProposal($request, $proposal);

        $key = 'approval-passkey-options:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 20)) {
            return response()->json(['message' => 'Too many attempts.'], 429);
        }
        RateLimiter::hit($key, 60);

        return response()->json(['publicKey' => $prepare($user)]);
    }

    public function confirm(Request $request, string $proposal): JsonResponse
    {
        $user = $request->user();
        $model = $this->findProposal($request, $proposal);

        $failKey = 'approval-passkey-confirm-fail:'.$user->id;
        if (RateLimiter::tooManyAttempts($failKey, 5)) {
            return response()->json(['message' => 'Too many attempts.'], 429);
        }

        $credentials = $request->validate([
            'id' => ['required', 'string'],
            'type' => ['required', 'string'],
            'rawId' => ['required', 'string'],
            'response.authenticatorData' => ['required', 'string'],
            'response.clientDataJSON' => ['required', 'string'],
            'response.signature' => ['required', 'string'],
        ]);

        $authData = $credentials['response']['authenticatorData'];
        try {
            $credentials['response']['authenticatorData'] = Base64UrlSafe::encodeUnpadded(Base64::decode($authData, true));
        } catch (Throwable) {
            // Already URL-safe base64: keep as sent.
        }
        $credentials = array_merge($request->all(), $credentials);
        $credentials['response'] = array_merge((array) $request->input('response', []), $credentials['response']);

        $captured = null;
        Event::listen(WebauthnAuthenticate::class, function ($event) use (&$captured): void {
            $captured = $event->credential ?? $event->webauthnKey ?? null;
        });

        $valid = false;
        try {
            $valid = (bool) app(CredentialAssertionValidator::class)($user, $credentials);
        } catch (Throwable) {
            $valid = false;
        }

        if ($valid && $captured !== null && (string) ($captured->user_id ?? '') !== (string) $user->id) {
            $valid = false;
        }

        if (! $valid) {
            RateLimiter::hit($failKey, 60);

            return response()->json(['message' => 'Passkey verification failed.'], 422);
        }

        app(PasskeyStepUp::class)->markConfirmed($user, $model);

        return response()->json(['confirmed' => true]);
    }

    private function findProposal(Request $request, string $proposal): ActionProposal
    {
        return ActionProposal::withoutGlobalScopes()
            ->where('team_id', $request->user()->current_team_id)
            ->where('status', ActionProposalStatus::Pending->value)
            ->findOrFail($proposal);
    }
}
