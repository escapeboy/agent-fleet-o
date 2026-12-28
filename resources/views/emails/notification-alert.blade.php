{{-- Title, body and team name can be agent- or user-written. They sit inside raw HTML blocks so markdown in them is not interpreted. --}}
<x-mail::message>
<h1>{{ $title }}</h1>

<div>{{ $body }}</div>

<div>Team: {{ $teamName }}</div>

<x-mail::button :url="$actionUrl">
Open
</x-mail::button>

[Manage notification preferences]({{ route('notifications.preferences') }})
</x-mail::message>
