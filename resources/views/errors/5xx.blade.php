{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{--
    Every 5xx the framework has no page of its own for (501, 502, 504 ...); see 4xx.blade.php.
--}}
@extends('errors::minimal')

@section('title', \Symfony\Component\HttpFoundation\Response::$statusTexts[$exception->getStatusCode()] ?? __('Server Error'))
@section('code', (string) $exception->getStatusCode())
@section('message', \Symfony\Component\HttpFoundation\Response::$statusTexts[$exception->getStatusCode()] ?? __('Server Error'))
