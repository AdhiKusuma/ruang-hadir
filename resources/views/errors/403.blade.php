@extends('errors.layout')

@section('title', 'Akses tidak diizinkan')
@section('code', '403')
@section('eyebrow', 'AKSES DITOLAK')
@section('heading', 'Anda tidak memiliki akses')
@section('message', 'Halaman ini hanya dapat dibuka oleh akun dengan izin yang sesuai.')
@section('secondary_url', url('/login'))
@section('secondary_label', 'Kembali ke login')
