{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{ __('mail.recovery_rejected.greeting', ['name' => $username]) }}

{{ __('mail.recovery_rejected.body', ['instance' => $instance, 'when' => $when, 'way' => $provider ?? __('mail.recovery_used.way.'.$method)]) }}

{{ __('mail.recovery_rejected.off') }}

{{ __('mail.recovery_rejected.unexpected') }}
