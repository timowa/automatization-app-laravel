<div class="space-y-8">
    @include('partials.standard-text-field', [
        'fieldId' => 'text-birthday-male',
        'label' => 'Поздравление для мужчин',
        'key' => $keys['birthday_male'],
        'value' => $texts[$keys['birthday_male']] ?? '',
        'placeholders' => $placeholders,
    ])
    @include('partials.standard-text-field', [
        'fieldId' => 'text-birthday-female',
        'label' => 'Поздравление для женщин',
        'key' => $keys['birthday_female'],
        'value' => $texts[$keys['birthday_female']] ?? '',
        'placeholders' => $placeholders,
    ])
</div>
