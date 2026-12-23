{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{--
    The view of the API reference (scalar/laravel, reference.blade.php), copied with one change: the start script
    carries the nonce of the request, so the policy of /docs/api (ADR-0023) can name it instead of allowing every
    inline script. Keep it in step with the package when Scalar is updated.
--}}
@extends('scalar::layout')

@section('content')
    <div id="app"></div>

    <script src="{{ \Scalar\Facades\Scalar::cdn() }}"></script>

    <script nonce="{{ App\Http\Security\SecurityHeaders::nonce(request()) }}">
       Scalar.createApiReference('#app', {!! \Scalar\Facades\Scalar::configurationJson() !!})
    </script>
@endsection
