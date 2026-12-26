<?php

namespace App\Livewire\Tools;

use App\Domain\Credential\Enums\CredentialType;
use App\Domain\Credential\Models\Credential;
use App\Domain\Tool\Actions\ActivatePlatformToolAction;
use App\Domain\Tool\Actions\CheckToolConnectionAction;
use App\Domain\Tool\Actions\DeactivatePlatformToolAction;
use App\Domain\Tool\Actions\DeleteToolAction;
use App\Domain\Tool\Actions\UpdateToolAction;
use App\Domain\Tool\Enums\ToolRiskLevel;
use App\Domain\Tool\Enums\ToolStatus;
use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\TeamToolActivation;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\McpOAuthClient;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

class ToolDetailPage extends Component
{
    public Tool $tool;

    public string $activeTab = 'overview';

    // Editing state
    public bool $editing = false;

    public string $editName = '';

    public string $editDescription = '';

    public int $editTimeout = 30;

    public string $editRiskLevel = '';

    // Platform tool activation
    public ?TeamToolActivation $activation = null;

    public array $credentialInputs = [];

    public string $proxyCredentialId = '';

    public function mount(Tool $tool): void
    {
        $this->tool = $tool;
        $this->proxyCredentialId = $tool->transport_config['proxy_credential_id'] ?? '';

        if ($tool->isPlatformTool()) {
            $this->activation = $tool->activationFor(auth()->user()->current_team_id);
            $this->initCredentialInputs();
        }
    }

    protected function initCredentialInputs(): void
    {
        $envVars = $this->tool->transport_config['env'] ?? [];
        $overrides = $this->activation->credential_overrides ?? [];

        foreach (array_keys($envVars) as $key) {
            $this->credentialInputs[$key] = $overrides[$key] ?? '';
        }
    }

    public function toggleStatus(): void
    {
        Gate::authorize('edit-content');

        $teamId = auth()->user()->current_team_id;

        if ($this->tool->isPlatformTool()) {
            if ($this->activation && $this->activation->isActive()) {
                app(DeactivatePlatformToolAction::class)->execute($this->tool, $teamId);
            } else {
                app(ActivatePlatformToolAction::class)->execute($this->tool, $teamId);
            }
            $this->activation = $this->tool->fresh()->activationFor($teamId);

            return;
        }

        $newStatus = $this->tool->status === ToolStatus::Active
            ? ToolStatus::Disabled
            : ToolStatus::Active;

        app(UpdateToolAction::class)->execute($this->tool, status: $newStatus);
        $this->tool->refresh();
    }

    public function saveCredentials(): void
    {
        Gate::authorize('edit-content');

        $teamId = auth()->user()->current_team_id;
        $overrides = array_filter($this->credentialInputs, fn ($v) => $v !== '');

        TeamToolActivation::updateOrCreate(
            ['team_id' => $teamId, 'tool_id' => $this->tool->id],
            [
                'status' => 'active',
                'credential_overrides' => $overrides,
                'activated_at' => now(),
            ],
        );

        $this->activation = $this->tool->fresh()->activationFor($teamId);
        session()->flash('message', 'Credentials saved and tool activated.');
    }

    public function startEdit(): void
    {
        if ($this->tool->isPlatformTool()) {
            return;
        }

        $this->editName = $this->tool->name;
        $this->editDescription = $this->tool->description ?? '';
        $this->editTimeout = $this->tool->settings['timeout'] ?? 30;
        $this->editRiskLevel = $this->tool->risk_level->value ?? '';
        $this->editing = true;
    }

    public function cancelEdit(): void
    {
        $this->editing = false;
        $this->resetValidation();
    }

    public function save(): void
    {
        Gate::authorize('edit-content');

        if ($this->tool->isPlatformTool()) {
            return;
        }

        $this->validate([
            'editName' => 'required|min:2|max:255',
            'editDescription' => 'max:1000',
            'editTimeout' => 'integer|min:1|max:300',
        ]);

        app(UpdateToolAction::class)->execute(
            $this->tool,
            name: $this->editName,
            description: $this->editDescription ?: null,
            settings: ['timeout' => $this->editTimeout],
            riskLevel: $this->editRiskLevel ? ToolRiskLevel::from($this->editRiskLevel) : null,
        );

        $this->tool->refresh();
        $this->editing = false;

        session()->flash('message', 'Tool updated successfully.');
    }

    public function saveProxyCredential(): void
    {
        Gate::authorize('edit-content');

        $config = $this->tool->transport_config ?? [];

        if ($this->proxyCredentialId) {
            $config['proxy_credential_id'] = $this->proxyCredentialId;
        } else {
            unset($config['proxy_credential_id']);
        }

        // Remove legacy proxy_url when switching to credential-based.
        unset($config['proxy_url']);

        $this->tool->update(['transport_config' => $config]);
        $this->tool->refresh();

        session()->flash('message', 'Proxy configuration saved.');
    }

    public function deleteTool(): void
    {
        Gate::authorize('edit-content');

        if ($this->tool->isPlatformTool()) {
            return;
        }

        app(DeleteToolAction::class)->execute($this->tool);

        session()->flash('message', 'Tool deleted.');
        $this->redirect(route('tools.index'));
    }

    public function checkConnection(): void
    {
        Gate::authorize('edit-content');

        if ($this->tool->isPlatformTool() || $this->tool->type !== ToolType::McpHttp) {
            return;
        }

        $key = 'tool-connection-check:'.$this->tool->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);
            session()->flash('error', "Too many connection checks. Please wait {$seconds} seconds.");

            return;
        }

        RateLimiter::hit($key, 60);

        $result = app(CheckToolConnectionAction::class)->execute($this->tool, 20);
        $this->tool->refresh();

        session()->forget(['message', 'error']);

        if ($result->healthy) {
            session()->flash('message', 'Connection successful.');
        } else {
            session()->flash('error', 'Connection check failed.');
        }
    }

    /**
     * MCP OAuth connection status for display. Never contains tokens.
     *
     * @return array{connected: bool, status: string|null, expires_at: string|null, last_error: string|null}
     */
    public function oauthStatus(): array
    {
        $oauth = app(McpOAuthClient::class)->oauth($this->tool);
        $status = is_string($oauth['status'] ?? null) ? $oauth['status'] : null;

        return [
            'connected' => ! empty($oauth['access_token']) && $status === McpOAuthClient::STATUS_CONNECTED,
            'status' => $status,
            'expires_at' => is_string($oauth['expires_at'] ?? null) ? $oauth['expires_at'] : null,
            'last_error' => is_string($oauth['last_error'] ?? null) ? $oauth['last_error'] : null,
        ];
    }

    public function render()
    {
        $agents = $this->tool->agents()->get();
        $linkedCredential = $this->tool->credential_id
            ? $this->tool->credential()->first(['id', 'name', 'credential_type', 'status'])
            : null;

        $middlewareConfigs = $this->tool->middlewareConfigs()->get();

        // `team_id` is required for the TeamEncryptedArray cast on `secret_data`
        // to resolve the per-team encryption key. Without it the cast falls
        // back to null and throws "no team key available" on v2 envelopes.
        $proxyCredentials = Credential::where('credential_type', CredentialType::Proxy)
            ->orderBy('name')
            ->get(['id', 'team_id', 'name', 'secret_data']);

        return view('livewire.tools.tool-detail-page', [
            'agents' => $agents,
            'riskLevels' => ToolRiskLevel::cases(),
            'linkedCredential' => $linkedCredential,
            'middlewareConfigs' => $middlewareConfigs,
            'proxyCredentials' => $proxyCredentials,
        ])->layout('layouts.app', ['header' => $this->tool->name]);
    }
}
