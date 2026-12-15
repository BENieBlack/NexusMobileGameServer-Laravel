@extends('layouts.dashboard')

@section('title', '権限がありません - Tool')

@section('content')
<style>
    .forbidden-page { max-width: 560px; margin: 80px auto; padding: 40px; background: #fff; border-radius: 10px; box-shadow: 0 2px 10px rgba(0, 0, 0, 0.05); text-align: center; }
    .forbidden-page h1 { font-size: 24px; color: #333; margin-bottom: 15px; }
    .forbidden-page p { color: #666; font-size: 16px; line-height: 1.6; margin-bottom: 24px; }
    .forbidden-page button { padding: 10px 18px; border: 0; border-radius: 6px; background: #667eea; color: #fff; cursor: pointer; }
</style>
<div class="forbidden-page">
    <h1>権限がありません</h1>
    <p>権限がありません。管理者に連絡してください。</p>
    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit">ログアウト</button>
    </form>
</div>
@endsection
