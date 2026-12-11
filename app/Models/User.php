<?php

namespace App\Models;

use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\TermsAcceptance;
use App\Domain\Shared\Models\UserSocialAccount;
use App\Domain\Shared\Services\NotificationPreferencesService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;
use LaravelWebauthn\WebauthnAuthenticatable;
use NotificationChannels\WebPush\HasPushSubscriptions;

class User extends Authenticatable implements OAuthenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, HasPushSubscriptions, HasUuids, Notifiable, TwoFactorAuthenticatable, WebauthnAuthenticatable;

    protected $fillable = [
        'name',
        'email',
        'email_verified_at',
        'password',
        'current_team_id',
        'theme',
        'notification_preferences',
        'changelog_seen_at',
        'terms_version',
        'terms_accepted_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted',
            'notification_preferences' => 'array',
            'changelog_seen_at' => 'datetime',
            'terms_version' => 'integer',
            'terms_accepted_at' => 'datetime',
            'email_undeliverable_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // A new address gets a fresh chance: clear the undeliverable flag.
        static::saving(function (User $user) {
            if ($user->isDirty('email')) {
                $user->email_undeliverable_at = null;
                $user->email_undeliverable_reason = null;
            }
        });
    }

    public function hasUndeliverableEmail(): bool
    {
        return $this->email_undeliverable_at !== null;
    }

    /**
     * Mail route for notifications. Null while the address is flagged as
     * undeliverable, except for password reset and email verification so a
     * flag can never lock the user out of their account.
     */
    public function routeNotificationForMail(mixed $notification = null): ?string
    {
        if ($this->hasUndeliverableEmail()
            && ! $notification instanceof ResetPassword
            && ! $notification instanceof VerifyEmail) {
            return null;
        }

        return $this->email;
    }

    public function getPreferences(): array
    {
        $defaults = NotificationPreferencesService::defaults();
        $saved = $this->notification_preferences ?? [];

        return array_merge($defaults, $saved);
    }

    public function prefersChannel(string $type, string $channel): bool
    {
        if ($channel === 'mail' && $this->hasUndeliverableEmail()) {
            return false;
        }

        return in_array($channel, $this->getPreferences()[$type] ?? []);
    }

    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'team_user')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function ownedTeams(): HasMany
    {
        return $this->hasMany(Team::class, 'owner_id');
    }

    /** @return BelongsTo<Team, $this> */
    public function currentTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'current_team_id');
    }

    public function switchTeam(Team $team): void
    {
        if (! $this->belongsToTeam($team)) {
            throw new \InvalidArgumentException('User does not belong to this team.');
        }

        $this->update(['current_team_id' => $team->id]);
        $this->setRelation('currentTeam', $team);
    }

    public function belongsToTeam(Team $team): bool
    {
        return $this->teams()->where('team_id', $team->id)->exists();
    }

    public function teamRole(Team $team): ?TeamRole
    {
        $pivot = $this->teams()->where('team_id', $team->id)->first()?->pivot;

        return $pivot ? TeamRole::from($pivot->role) : null;
    }

    /**
     * Sanctum personal access tokens (REST API tokens).
     *
     * The User model uses Passport's HasApiTokens (for MCP OAuth2), which means
     * the inherited tokens() relation returns Passport OAuth tokens — NOT Sanctum
     * personal access tokens. Use this method anywhere Sanctum PATs are needed.
     *
     * @return MorphMany<PersonalAccessToken, $this>
     */
    public function sanctumTokens(): MorphMany
    {
        return $this->morphMany(PersonalAccessToken::class, 'tokenable');
    }

    public function socialAccounts(): HasMany
    {
        return $this->hasMany(UserSocialAccount::class);
    }

    /** @return HasMany<TermsAcceptance, $this> */
    public function termsAcceptances(): HasMany
    {
        return $this->hasMany(TermsAcceptance::class);
    }

    public function hasAcceptedCurrentTerms(): bool
    {
        $current = config('terms.current_version');

        return $current === 0 || ($this->terms_version !== null && $this->terms_version >= $current);
    }

    public function isTeamOwner(?Team $team = null): bool
    {
        $team ??= $this->currentTeam;

        return $team && $this->teamRole($team) === TeamRole::Owner;
    }

    public function hasTeamRole(TeamRole $role, ?Team $team = null): bool
    {
        $team ??= $this->currentTeam;

        return $team && $this->teamRole($team) === $role;
    }
}
