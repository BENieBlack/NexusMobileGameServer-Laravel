<style>
    fieldset.checks { display: grid; gap: 8px; border: 1px solid #e5e7eb; border-radius: 6px; padding: 12px; }
    fieldset.checks legend { font-weight: 700; padding: 0 6px; }
    label.check { display: flex; gap: 8px; align-items: center; font-weight: 400; }
    label.check input { padding: 0; }
</style>
<fieldset class="checks">
    <legend>ロール</legend>
    @forelse ($roles as $role)
    <label class="check"><input type="checkbox" name="roles[]" value="{{ $role->id }}" @checked(in_array($role->id, old('roles', $checkedRoleIds ?? []), true))>{{ $role->name }}（{{ $role->id }}）</label>
    @empty
    <span>ロールがありません。</span>
    @endforelse
</fieldset>
