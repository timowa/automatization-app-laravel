<div class="space-y-8">
    @include('partials.standard-text-field', [
        'fieldId' => 'text-welcome',
        'label' => 'Текст автоприветствия',
        'key' => $keys['welcome'],
        'value' => $texts[$keys['welcome']] ?? '',
        'placeholders' => $placeholders,
    ])
</div>
