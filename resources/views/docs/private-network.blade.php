<x-layouts.docs
    title="Private Network (Tailscale)"
    description="Reach a self-hosted FleetQ Docker stack and your local agents over a Tailscale tailnet without exposing FleetQ to the public internet."
    page="private-network"
>
    <h1 class="text-3xl font-bold tracking-tight text-gray-900">Private Network (Tailscale)</h1>
    <p class="mt-4 text-gray-600">
        This guide shows how to run a self-hosted FleetQ Docker stack that only devices on your
        <strong>Tailscale tailnet</strong> can reach. Nothing is published on a public IP address.
    </p>

    {{-- Why --}}
    <h2 class="mt-10 text-xl font-bold text-gray-900">Why a private network</h2>
    <p class="mt-2 text-sm text-gray-600">
        FleetQ holds API keys, credentials and agent output. If only you and your team use it, there is no need to put it
        on the public internet. With Tailscale, your laptop, phone and MCP clients reach FleetQ over the tailnet, and
        everyone else gets nothing.
    </p>

    {{-- Publish the port --}}
    <h2 class="mt-10 text-xl font-bold text-gray-900">1. Publish the app port on the host only</h2>
    <p class="mt-2 text-sm text-gray-600">
        The default <code class="text-xs">docker-compose.yml</code> publishes no host port for the
        <code class="text-xs">nginx</code> service. Add a <code class="text-xs">docker-compose.override.yml</code> next to it
        that publishes nginx on the host's loopback address only, so nothing outside the host can connect directly:
    </p>

    <x-docs.code lang="yaml" title="docker-compose.override.yml">
services:
  nginx:
    ports:
      - "127.0.0.1:8080:80"</x-docs.code>

    <p class="mt-3 text-sm text-gray-600">
        Docker Compose merges this file on top of <code class="text-xs">docker-compose.yml</code> automatically. The
        repository's <code class="text-xs">docker-compose.override.yml.example</code> shows the same override pattern.
        Restart the stack with <code class="text-xs">docker compose up -d</code>.
    </p>

    {{-- tailscale serve --}}
    <h2 class="mt-10 text-xl font-bold text-gray-900">2. Serve it on the tailnet</h2>
    <p class="mt-2 text-sm text-gray-600">
        Install Tailscale on the Docker host, join it to your tailnet, then run:
    </p>

    <x-docs.code lang="bash">
tailscale serve --bg 8080</x-docs.code>

    <p class="mt-3 text-sm text-gray-600">
        Tailscale terminates HTTPS with a certificate for the machine's tailnet name and forwards requests to
        <code class="text-xs">127.0.0.1:8080</code>. FleetQ is then available at
        <code class="text-xs">https://&lt;machine&gt;.&lt;tailnet&gt;.ts.net</code>, and only devices on your tailnet can
        reach it.
    </p>

    {{-- APP_URL --}}
    <h2 class="mt-10 text-xl font-bold text-gray-900">3. Set APP_URL</h2>
    <p class="mt-2 text-sm text-gray-600">
        Point <code class="text-xs">APP_URL</code> in <code class="text-xs">.env</code> at the tailnet hostname:
    </p>

    <x-docs.code lang="bash" title=".env">
APP_URL=https://&lt;machine&gt;.&lt;tailnet&gt;.ts.net
SESSION_SECURE_COOKIE=true</x-docs.code>

    <ul class="mt-3 list-disc space-y-1 pl-5 text-sm text-gray-600">
        <li>An <code class="text-xs">https</code> <code class="text-xs">APP_URL</code> makes FleetQ generate https links.</li>
        <li>The OAuth redirect URIs in <code class="text-xs">.env.example</code> are built from
            <code class="text-xs">${APP_URL}</code>, so they follow the new hostname. Register the same URLs with each
            OAuth provider you use.</li>
        <li><code class="text-xs">SESSION_SECURE_COOKIE=true</code> works because the browser talks to FleetQ over https.</li>
    </ul>

    {{-- Trusted proxies --}}
    <h2 class="mt-10 text-xl font-bold text-gray-900">4. Trusted proxies</h2>
    <p class="mt-2 text-sm text-gray-600">
        FleetQ trusts <code class="text-xs">X-Forwarded-*</code> headers only from these ranges, set in
        <code class="text-xs">bootstrap/app.php</code>:
    </p>

    <ul class="mt-3 list-disc space-y-1 pl-5 text-sm text-gray-600">
        <li><code class="text-xs">10.0.0.0/8</code></li>
        <li><code class="text-xs">172.16.0.0/12</code></li>
        <li><code class="text-xs">192.168.0.0/16</code></li>
        <li><code class="text-xs">127.0.0.1/32</code></li>
    </ul>

    <p class="mt-3 text-sm text-gray-600">
        <code class="text-xs">tailscale serve</code> runs on the host and connects to the published port, so the request
        reaches the containers through the Docker bridge gateway. That address falls inside the trusted ranges, so FleetQ
        sees the real client IP and knows the request arrived over https.
    </p>

    <x-docs.callout type="warning">
        Tailscale's own address range, <code class="text-xs">100.64.0.0/10</code>, is <strong>not</strong> trusted. If you
        put a reverse proxy on another machine that connects to FleetQ from its tailnet IP, FleetQ ignores its forwarded
        headers: client IPs collapse onto the proxy's address and https is not detected. Run
        <code class="text-xs">tailscale serve</code> on the Docker host as shown above.
    </x-docs.callout>

    {{-- MCP clients --}}
    <h2 class="mt-10 text-xl font-bold text-gray-900">5. MCP clients</h2>
    <p class="mt-2 text-sm text-gray-600">
        MCP clients on tailnet devices connect to the ts.net hostname. The endpoints below use this site's
        <code class="text-xs">APP_URL</code>; replace the base URL with
        <code class="text-xs">https://&lt;machine&gt;.&lt;tailnet&gt;.ts.net</code> for your server:
    </p>

    <x-docs.code lang="json" title="MCP client config — full server">
{
  "mcpServers": {
    "agent-fleet": {
      "url": "{{ url('/mcp/full') }}",
      "headers": {
        "Authorization": "Bearer YOUR_TOKEN"
      }
    }
  }
}</x-docs.code>

    <p class="mt-3 text-sm text-gray-600">
        For clients with tool-count limits, use the compact server at <code class="text-xs">{{ url('/mcp') }}</code>.
        Hosted clients that do not run on your tailnet cannot reach a tailnet-only server. See
        <a href="{{ route('docs.show', 'mcp-server') }}" class="text-primary-600 hover:underline">MCP Server</a>
        for tokens, OAuth and the full setup.
    </p>

    {{-- Local agents and the bridge --}}
    <h2 class="mt-10 text-xl font-bold text-gray-900">6. Local agents and the bridge</h2>
    <p class="mt-2 text-sm text-gray-600">
        To run agents on your own machine, start <code class="text-xs">fleetq-bridge serve</code> there. The
        <strong>Connect via URL</strong> form in Team Settings expects a public HTTPS tunnel URL. With Tailscale, use
        Funnel:
    </p>

    <x-docs.code lang="bash">
fleetq-bridge serve --secret YOUR_BRIDGE_SECRET
tailscale funnel 8765</x-docs.code>

    <p class="mt-3 text-sm text-gray-600">
        In the form, paste the Funnel URL as the Tunnel URL, set <strong>Tunnel Provider</strong> to
        <strong>Tailscale Funnel</strong>, and enter the same bearer token you passed with
        <code class="text-xs">--secret</code> as the Secret Token.
    </p>

    <x-docs.callout type="warning">
        Funnel makes the bridge reachable from the internet, not only from your tailnet. Always start
        <code class="text-xs">fleetq-bridge serve</code> with <code class="text-xs">--secret</code> when you use Funnel.
    </x-docs.callout>

    <p class="mt-3 text-sm text-gray-600">
        See <a href="{{ route('docs.show', 'local-agents') }}" class="text-primary-600 hover:underline">Local Agents</a>
        for how FleetQ controls agents that run through the bridge.
    </p>
</x-layouts.docs>
