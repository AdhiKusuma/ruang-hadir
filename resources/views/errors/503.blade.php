@extends('errors.layout')

@section('title', 'Layanan sementara tidak tersedia')
@section('code', '503')
@section('eyebrow', 'PEMELIHARAAN SISTEM')
@section('heading', 'Ruang Hadir sedang disiapkan')
@section('message', 'Layanan akan kembali tersedia dalam beberapa saat. Silakan coba lagi nanti.')
@section('secondary_url', url('/login'))
@section('secondary_label', 'Kembali ke login')
