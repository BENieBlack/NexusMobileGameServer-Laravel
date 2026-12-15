<style>
    fieldset.checks { display: grid; gap: 8px; border: 1px solid #e5e7eb; border-radius: 6px; padding: 12px; }
    fieldset.checks legend { font-weight: 700; padding: 0 6px; }
    label.check { display: flex; gap: 8px; align-items: center; font-weight: 400; }
    label.check input { padding: 0; }
</style>
@foreach ($pageGroups as $group => $pages)
<fieldset class="checks">
    <legend>{{ $group }}</legend>
    @foreach ($pages as $page)
    <label class="check"><input type="checkbox" name="pages[]" value="{{ $page->value }}" @checked(in_array($page->value, old('pages', $checkedPageIds ?? []), true))>{{ $page->label() }}（{{ $page->value }}）</label>
    @endforeach
</fieldset>
@endforeach
