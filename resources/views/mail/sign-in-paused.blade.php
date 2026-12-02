{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{ __('mail.paused.greeting', ['name' => $username]) }}

{{ __('mail.paused.body', ['time' => $until]) }}
@if ($hasPasskey)

{{ __('mail.paused.passkey') }}
@endif

{{ __('mail.paused.unexpected') }}
