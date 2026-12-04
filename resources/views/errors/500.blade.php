@extends('errors.layout')

@section('title', 'Terjadi gangguan')
@section('code', '500')
@section('eyebrow', 'GANGGUAN SERVER')
@section('heading', 'Ada yang sedang kami perbaiki')
@section('message', 'Server mengalami kendala sementara. Coba muat ulang halaman beberapa saat lagi.')
@section('secondary_url', url('/login'))
@section('secondary_label', 'Kembali ke login')
