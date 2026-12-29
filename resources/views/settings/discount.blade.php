<div class="space-y-8">
    @include('partials.standard-text-field', [
        'fieldId' => 'text-birthday-discount',
        'label' => 'Текст скидки на день рождения',
        'key' => $keys['birthday_discount'],
        'value' => $texts[$keys['birthday_discount']] ?? '',
        'placeholders' => $placeholders,
    ])
</div>
