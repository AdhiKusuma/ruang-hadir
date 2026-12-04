@extends('errors.layout')

@section('title', 'Terlalu banyak permintaan')
@section('code', '429')
@section('eyebrow', 'COBA LAGI NANTI')
@section('heading', 'Permintaan sedang terlalu banyak')
@section('message', 'Tunggu sebentar, lalu muat ulang halaman untuk melanjutkan.')
@section('secondary_url', url('/login'))
@section('secondary_label', 'Kembali ke login')
