{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{ __('mail.recovery.greeting', ['name' => $username]) }}

{{ __('mail.recovery.body', ['instance' => $instance]) }}

{{ $url }}

{{ __('mail.recovery.expiry', ['expires' => $expires]) }}

{{ __('mail.recovery.unexpected') }}
