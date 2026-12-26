<?php

return [
    'label' => ['Testcode', ''],
    'types' => ['content'],
    'fields' => [
        'title' => ['label' => ['Titel', ''], 'inputType' => 'text', 'eval' => ['mandatory' => true]],
        'code' => ['label' => ['Code', ''], 'inputType' => 'textarea', 'eval' => ['preserveTags' => true]],
    ],
];
