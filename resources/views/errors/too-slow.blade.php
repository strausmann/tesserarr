{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{-- A page whose database statement ran into its time limit (ADR-0045). --}}
@extends('errors.minimal')

@section('title', __('request.too_slow'))
@section('code', '503')
@section('message', __('request.too_slow'))
