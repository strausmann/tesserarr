{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{ __('mail.invitation.greeting') }}

{{ __('mail.invitation.body', ['instance' => $instance]) }}

{{ $url }}

{{ __('mail.invitation.expiry', ['expires' => $expires]) }}

{{ __('mail.invitation.ignore') }}
