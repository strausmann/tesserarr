{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{--
    Every 4xx the framework has no page of its own for (405, 400 of a refused host, 413 ...): without this view
    Symfony's "An Error Occurred" page answers, whose style element carries no nonce (ADR-0023).
--}}
@extends('errors::minimal')

@section('title', \Symfony\Component\HttpFoundation\Response::$statusTexts[$exception->getStatusCode()] ?? __('Error'))
@section('code', (string) $exception->getStatusCode())
@section('message', \Symfony\Component\HttpFoundation\Response::$statusTexts[$exception->getStatusCode()] ?? __('Error'))
