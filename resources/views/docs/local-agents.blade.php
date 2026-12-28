<x-layouts.docs
    title="Local Agents (Claude Code, Codex)"
    description="How FleetQ runs and controls local Claude Code and Codex agents: per-run permission lists, approvals for refused tool calls, shell command rules and troubleshooting."
    page="local-agents"
>
    <h1 class="text-3xl font-bold tracking-tight text-gray-900">Local Agents — Claude Code &amp; Codex</h1>
    <p class="mt-4 text-gray-600">
        FleetQ can run agents on the <strong>Claude Code</strong> and <strong>Codex</strong> command-line tools instead
        of a cloud LLM API. The CLIs are detected on the host machine (or through the bridge) and runs cost
        <strong>zero credits</strong>. This page explains what a local agent is allowed to do and how to fix the most
        common errors.
    </p>

    {{-- Claude Code permissions --}}
    <h2 class="mt-10 text-xl font-bold text-gray-900">How Claude Code is controlled</h2>
    <p class="mt-2 text-sm text-gray-600">
        When FleetQ starts Claude Code directly on its own host, the run starts with <code class="rounded bg-gray-100 px-1 text-xs">--permission-mode dontAsk</code>
        and a per-run <code class="rounded bg-gray-100 px-1 text-xs">--settings</code> allow/deny list. In
        <em>dontAsk</em> mode, Claude Code refuses every tool call that is not explicitly allowed, so this list is the
        agent's whole toolbox:
    </p>
    <ul class="mt-3 list-disc space-y-1 pl-5 text-sm text-gray-600">
        <li><code class="text-xs">Read</code>, <code class="text-xs">Glob</code> and <code class="text-xs">Grep</code> are always allowed.</li>
        <li><code class="text-xs">Edit</code> and <code class="text-xs">Write</code> are allowed only inside the run's working directory.</li>
        <li><code class="text-xs">Bash</code> is allowed unless the agent's shell access is turned off (<code class="text-xs">allow_shell = false</code>).
            There is no switch for this in the agent form yet; set it through the REST API with
            <code class="text-xs">PUT /api/v1/agents/{id}</code> and <code class="text-xs">{"config": {"allow_shell": false}}</code>.</li>
        <li><code class="text-xs">Bash(sudo:*)</code> is always denied.</li>
        <li>MCP servers attached to the run are allowed as <code class="text-xs">mcp__&lt;server&gt;</code>, unless the tool is on the agent's deny list — then it is denied.</li>
        <li>Lasting per-agent grants (see below) are merged in.</li>
    </ul>

    <x-docs.code lang="json" title="Example --settings payload">
{
  "permissions": {
    "allow": [
      "Read", "Glob", "Grep", "Bash",
      "Edit(//path/to/workdir/**)",
      "Write(//path/to/workdir/**)",
      "mcp__github"
    ],
    "deny": [
      "Bash(sudo:*)",
      "mcp__slack"
    ]
  }
}</x-docs.code>

    <x-docs.callout type="warning">
        This allow/deny list and the approvals below apply only to Claude Code running directly on the FleetQ host.
        Runs that go through the bridge do not receive this list: they follow the Claude Code CLI settings on the
        bridge machine, so restrict tools there. The hosted VPS runner, available to super-admins only, receives the same list
        for its non-assistant runs, and its refused tool calls become approval requests too.
    </x-docs.callout>

    {{-- Approvals --}}
    <h2 class="mt-10 text-xl font-bold text-gray-900">Approvals for refused tool calls</h2>
    <p class="mt-2 text-sm text-gray-600">
        When Claude Code, run directly on the FleetQ host, refuses a tool call because it is not on the allow list, FleetQ turns the refusal into a
        pending approval request (target type <code class="rounded bg-gray-100 px-1 text-xs">{{ \App\Domain\Approval\Actions\CreatePermissionDenialProposalsAction::TARGET_TYPE }}</code>).
        At most {{ \App\Domain\Approval\Actions\CreatePermissionDenialProposalsAction::MAX_PROPOSALS_PER_RUN }} requests are created per run. The request holds only the permission rule and the tool name —
        never the raw command or tool arguments.
    </p>
    <p class="mt-2 text-sm text-gray-600">
        Approving a request saves a lasting allow rule in the agent's
        <code class="rounded bg-gray-100 px-1 text-xs">{{ \App\Infrastructure\AI\Gateways\ClaudeCodeSettingsBuilder::GRANTS_CONFIG_KEY }}</code>, so the next run may use that tool.
        An allow rule never lifts <code class="text-xs">sudo</code>, a deny rule, a denied MCP server or
        <code class="text-xs">allow_shell = false</code>.
        See <a href="{{ route('docs.show', 'approvals') }}" class="text-primary-600 hover:underline">Approvals &amp; Human Tasks</a>.
    </p>

    {{-- Usage and limits --}}
    <h2 class="mt-10 text-xl font-bold text-gray-900">Usage and limits</h2>
    <p class="mt-2 text-sm text-gray-600">
        Claude Code runs cost <strong>zero credits</strong>, but FleetQ records the real input, output and cache token counts that
        Claude Code reports. Other local agents get estimated counts.
    </p>
    <p class="mt-2 text-sm text-gray-600">
        FleetQ also keeps the last limit status Claude Code reported for each limit window: 5-hour, Weekly and others.
        For each window it shows the status (<code class="text-xs">allowed</code>, <code class="text-xs">allowed_warning</code>,
        <code class="text-xs">rejected</code> or <code class="text-xs">reset</code>), the utilization when Claude Code reports it
        and the reset time. You can see it in <strong>Settings → Local Agents</strong> on self-hosted installs and through the
        MCP tool <code class="rounded bg-gray-100 px-1 text-xs">local_agent_usage_get</code>, which is on the full server
        (<code class="text-xs">/mcp/full</code>) only, names the windows by their raw keys
        (<code class="text-xs">five_hour</code>, <code class="text-xs">seven_day</code>, ...) and, on the cloud, is open to super-admins only
        (see <a href="{{ route('docs.show', 'mcp-server') }}" class="text-primary-600 hover:underline">MCP Server</a>).
        This status is held in the cache only, for up to {{ intdiv(\App\Infrastructure\AI\Services\ClaudeCodeUsageMeter::TTL_SECONDS, 86400) }} days,
        so it disappears when the cache is flushed.
    </p>
    <p class="mt-2 text-sm text-gray-600">
        When the usage limit is reached, the run fails with
        <code class="rounded bg-gray-100 px-1 text-xs">Local agent '...' hit its usage limit (...); resets at ...</code>.
        Crew tasks instead wait for the reset and try again, up to {{ \App\Domain\Crew\Jobs\ExecuteCrewTaskJob::MAX_LIMIT_WAITS }} times per attempt.
        After that the attempt fails and the task's normal retries apply.
        Agent and skill steps in workflows and playbooks also wait for the reset, with the same maximum of
        {{ \App\Infrastructure\AI\Services\ClaudeUsageLimitWait::MAX_WAITS }} waits.
    </p>

    {{-- Session resume --}}
    <h2 class="mt-10 text-xl font-bold text-gray-900">Session resume for crew tasks</h2>
    <p class="mt-2 text-sm text-gray-600">
        For Claude Code crew tasks that run directly on the FleetQ host, FleetQ saves the Claude Code session.
        A retry resumes that session, and sends only the user prompt, only when the system prompt, working directory and model are unchanged.
        Otherwise, or when the resumed run exits without a result, FleetQ starts one fresh session.
        A resumed run that returns an error result (for example a reached usage limit) fails without that fallback.
        See <a href="{{ route('docs.show', 'crews') }}" class="text-primary-600 hover:underline">Crews</a>.
    </p>

    {{-- Command rules --}}
    <h2 class="mt-10 text-xl font-bold text-gray-900">Shell command rules (Allow / Ask / Block)</h2>
    <p class="mt-2 text-sm text-gray-600">
        Each agent can have a list of shell command rules, one per line, in the form
        <code class="rounded bg-gray-100 px-1 text-xs">allow|ask|block: command prefix</code>.
        The longest matching prefix wins, chained commands (<code class="text-xs">&amp;&amp;</code>, <code class="text-xs">;</code>,
        <code class="text-xs">|</code>) are checked part by part, and the strictest result counts: Block, then Ask, then Allow.
    </p>
    <p class="mt-2 text-sm text-gray-600">An agent without its own rules gets these defaults:</p>
    <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-600">
        @foreach (\App\Domain\Agent\DTOs\CommandRule::defaults() as $rule)
            <li><code class="rounded bg-gray-100 px-1 text-xs">{{ $rule->toLine() }}</code></li>
        @endforeach
    </ul>

    <p class="mt-2 text-sm text-gray-600">
        The rules are enforced only for Claude Code started directly on the FleetQ host, including the hosted VPS runner,
        through a <code class="text-xs">PreToolUse</code> hook on the <code class="text-xs">Bash</code> and
        <code class="text-xs">Monitor</code> tools. Bridge and Codex runs are not covered.
    </p>
    <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-600">
        <li><strong>Block</strong>: the command is refused. An approval never lifts it.</li>
        <li><strong>Ask</strong>: the command is refused now and FleetQ creates an approval request for that rule's prefix.
            After approval the command is allowed from the next run.</li>
        <li><strong>Allow</strong>: the command goes on to the permission list above.</li>
        <li>Commands hidden in substitutions, <code class="text-xs">eval</code> or <code class="text-xs">sh -c</code> are
            refused without an approval request, unless a Block rule already refuses them.</li>
        <li>If the check cannot run, the command is refused. If an agent's stored rules are invalid, its shell is turned off.</li>
    </ul>

    <x-docs.callout type="warning">
        Rules match command text and are <strong>not a sandbox</strong>. They do not see what happens inside scripts,
        aliases or other interpreters, or a subcommand with flags placed before it
        (<code class="text-xs">git -C dir push</code>). To take the shell away completely, set
        <code class="rounded bg-gray-100 px-1 text-xs">allow_shell = false</code>.
    </x-docs.callout>

    {{-- Codex --}}
    <h2 class="mt-10 text-xl font-bold text-gray-900">Codex</h2>
    <p class="mt-2 text-sm text-gray-600">
        Codex agents run as <code class="rounded bg-gray-100 px-1 text-xs">codex exec --json --full-auto</code> under
        Codex's own sandbox. The Claude Code allow/deny lists and the approvals for refused tool calls described above
        do not apply to Codex runs.
    </p>

    {{-- Troubleshooting --}}
    <h2 class="mt-10 text-xl font-bold text-gray-900">Troubleshooting</h2>
    <h3 class="mt-6 text-base font-semibold text-gray-900">Claude Code rejected the selected model</h3>
    <p class="mt-2 text-sm text-gray-600">
        The run fails with an error like
        <code class="rounded bg-gray-100 px-1 text-xs">Local agent 'Claude Code' cannot use the model '...': Claude Code says it does not exist or this account has no access to it.</code>
        Older CLI versions may instead exit with
        <code class="rounded bg-gray-100 px-1 text-xs">Local agent 'Claude Code' failed (exit code N): ...</code>
        and output that mentions the model. Either way, the installed <code class="text-xs">claude</code> CLI, or the
        account it is signed in with, does not accept the model set on the agent.
    </p>
    <p class="mt-2 text-sm text-gray-600">
        To fix it, open the agent, click the <strong>Edit Agent</strong> (pencil) button, set <strong>Provider</strong> to
        <em>Claude Code (Local)</em> and pick one of these models:
    </p>
    <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-600">
        @foreach ((array) config('llm_providers.claude-code.models', []) as $modelKey => $model)
            <li><code class="rounded bg-gray-100 px-1 text-xs">{{ $modelKey }}</code> — {{ is_array($model) ? ($model['label'] ?? $modelKey) : $modelKey }}</li>
        @endforeach
    </ul>
    <p class="mt-2 text-sm text-gray-600">
        Aliases such as <code class="text-xs">sonnet</code>, <code class="text-xs">opus</code> and
        <code class="text-xs">haiku</code> follow the latest model available to the installed CLI. If a model is still
        rejected, update the <code class="text-xs">claude</code> CLI on the host and check that its account has access
        to that model.
    </p>

    <x-docs.callout type="tip">
        See also: <a href="{{ route('docs.show', 'agents') }}" class="font-medium underline">Agents</a>,
        <a href="{{ route('docs.show', 'agent-sessions') }}" class="font-medium underline">Agent Sessions</a>,
        <a href="{{ route('docs.show', 'approvals') }}" class="font-medium underline">Approvals</a>,
        <a href="{{ route('docs.show', 'mcp-server') }}" class="font-medium underline">MCP Server</a>,
        <a href="{{ route('docs.show', 'security') }}" class="font-medium underline">Security</a>.
    </x-docs.callout>

    <p class="mt-6 text-sm text-gray-600">
        To reach a self-hosted FleetQ server and your bridge over a Tailscale tailnet instead of the public internet, see
        <a href="{{ route('docs.show', 'private-network') }}" class="text-primary-600 hover:underline">Private Network (Tailscale)</a>.
    </p>
</x-layouts.docs>
