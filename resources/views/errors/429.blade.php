{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{-- A throttled page loaded in full (the self-test, the API document): the same sentence the interface shows. --}}
@extends('errors::minimal')

@php
    $seconds = (int) ($exception->getHeaders()['Retry-After'] ?? 0);
    $message = match (true) {
        $seconds <= 0 => __('request.throttled'),
        $seconds < 60 => __('request.throttled_seconds', ['seconds' => $seconds]),
        $seconds < 3600 => __('request.throttled_minutes', ['minutes' => (int) ceil($seconds / 60)]),
        default => __('request.throttled_hours', ['hours' => (int) ceil($seconds / 3600)]),
    };
@endphp

@section('title', __('request.throttled'))
@section('code', '429')
@section('message', $message)
