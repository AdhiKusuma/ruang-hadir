@extends('errors.layout')

@section('title', 'Halaman tidak ditemukan')
@section('code', '404')
@section('eyebrow', 'HALAMAN TIDAK DITEMUKAN')
@section('heading', 'Halaman yang dicari tidak ada')
@section('message', 'Tautan mungkin sudah berubah atau halaman tersebut sudah dipindahkan.')
@section('secondary_url', url('/login'))
@section('secondary_label', 'Kembali ke login')
