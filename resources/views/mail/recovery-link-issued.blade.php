{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{ __('mail.recovery_issued.greeting', ['name' => $username]) }}

{{ __('mail.recovery_issued.body', ['instance' => $instance]) }}

{{ __('mail.recovery_issued.unexpected') }}
