@extends('errors.layout')

@section('title', 'Sesi berakhir')
@section('code', '419')
@section('eyebrow', 'SESI BERAKHIR')
@section('heading', 'Sesi Anda sudah berakhir')
@section('message')
    Halaman ini sudah tidak aktif. Muat ulang halaman untuk melanjutkan.
    Jika masih muncul, silakan masuk kembali ke akun Anda.
@endsection
@section('secondary_url', url('/login'))
@section('secondary_label', 'Kembali ke login')
