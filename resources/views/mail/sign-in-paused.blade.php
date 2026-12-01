{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{ __('mail.paused.greeting', ['name' => $username]) }}

{{ __('mail.paused.body', ['time' => $until]) }}

{{ __('mail.paused.unexpected') }}
