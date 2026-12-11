@php($undeliverableUser = auth()->user())
@if ($undeliverableUser?->email_undeliverable_at)
    <div role="alert" class="border-b border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-800 lg:px-6">
        Emails to <strong>{{ $undeliverableUser->email }}</strong> are being rejected by the mail server, so approval and budget alerts are only shown in-app and by push.
        @if (Route::has('profile'))
            <a href="{{ route('profile') }}" class="font-medium underline">Update your email address.</a>
        @else
            Update your email address.
        @endif
    </div>
@endif
