{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{ __('mail.recovery_used.greeting', ['name' => $username]) }}

{{ __('mail.recovery_used.body', ['instance' => $instance, 'when' => $when, 'way' => $provider ?? __('mail.recovery_used.way.'.$method)]) }}

{{ __('mail.recovery_used.off') }}

{{ __('mail.recovery_used.unexpected') }}
