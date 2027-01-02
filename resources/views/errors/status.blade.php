{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{--
    The status page in words a person can act on (lang/*.json, "error_page.*"), for the codes with a sentence of their
    own and, through "error_page.4xx" and "error_page.5xx", for every other one. A 403 that names its reason keeps it: those
    are translated where they are thrown. A missing permission (an AuthorizationException behind the answer) carries a
    code of the authorization or the framework's own sentence, neither of which is for a person: never shown.
--}}
@extends('errors::minimal')

@php
    $status = $exception->getStatusCode();
    $key = \Illuminate\Support\Facades\Lang::has("error_page.$status.message") ? $status : ($status >= 500 ? '5xx' : '4xx');
    $denied = $exception->getPrevious() instanceof \Illuminate\Auth\Access\AuthorizationException;
    $reason = $status === 403 && ! $denied ? $exception->getMessage() : '';
    $message = $reason === '' ? __("error_page.$key.message") : __($reason);
@endphp

@section('title', __("error_page.$key.title"))
@section('code', (string) $status)
@section('message', $message)
