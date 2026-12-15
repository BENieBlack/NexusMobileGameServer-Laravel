@extends('layouts.dashboard')
@section('title', 'ページ一覧 - Tool')
@section('content')
<div class="page">
    @include('adm.partials.index')
    <div class="toolbar"><h1>ページ一覧</h1></div>
    <p>ページ ID はコード（AdminPage）が正本です。ロールに許可を付けると、行が無いページは自動で作られます。</p>
    <table><thead><tr><th>ID</th><th>名前</th><th>状態</th></tr></thead><tbody>
    @foreach ($known as $row)<tr><td>{{ $row['id'] }}</td><td>{{ $row['label'] }}</td><td>{{ $row['exists'] ? '行あり' : '行が無い（許可が付くと作られる）' }}</td></tr>@endforeach
    @foreach ($stale as $id)<tr><td>{{ $id }}</td><td></td><td>enum に無い古い行</td></tr>@endforeach
    </tbody></table>
</div>
@endsection
