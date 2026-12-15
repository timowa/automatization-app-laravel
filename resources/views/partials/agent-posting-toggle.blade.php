<input type="hidden" form="agent-form" name="posting[{{ $channel }}]" value="0" @disabled(!$posting['connected'])>
<label class="inline-flex items-center gap-2 text-sm font-medium {{ $posting['connected'] ? 'cursor-pointer' : 'cursor-not-allowed text-gray-500' }}">
    <input type="checkbox" form="agent-form" name="posting[{{ $channel }}]" value="1" role="switch" class="peer sr-only" @checked($posting['connected'] && $posting['allowed']) @disabled(!$posting['connected'])>
    <span aria-hidden="true" class="relative h-6 w-11 shrink-0 rounded-full bg-gray-400 after:absolute after:top-1 after:left-1 after:h-4 after:w-4 after:rounded-full after:border after:border-gray-400 after:bg-white after:transition-[left] peer-disabled:opacity-60 peer-checked:bg-blue-600 peer-checked:after:left-6 peer-focus-visible:ring-2 peer-focus-visible:ring-blue-600 peer-focus-visible:ring-offset-2"></span>
    <span>Разрешить публикацию</span>
</label>

@if ($posting['connected'] && $posting['unavailable'])
    <p class="text-sm text-gray-600">{{ $posting['unavailable'] }}</p>
@endif
