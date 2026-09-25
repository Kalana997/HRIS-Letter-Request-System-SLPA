<?php

return [
    // Populate only with confirmed business mappings and real administrative values.
    'source_mappings' => [],
    'admin_values' => [
        'HRDNEXTNT' => 'Sri Lanka Ports Authority Service Letter',
        'HRDEX' => 'Sri Lanka Ports Authority Service Letter',
        'මාසකොවිධානො' => 'ශ්‍රී ලංකා වරාය අධිකාරියේ සේවා ලිපිය',
        'Dear_SirMadam' => 'Dear Sir/Madam',
    ],
    'template_values' => [],
    'request_defaults' => [],
    'template_request_defaults' => [],
    'recipients' => [
        'English' => [
            'id' => 'slpa-head-office-en',
            'name' => 'Sri Lanka Ports Authority',
            'organization_head' => 'The Manager',
            'address_line_1' => 'Sri Lanka Ports Authority',
            'address_line_2' => 'No. 19, Chaithya Road, Colombo 01',
            'address_line_3' => 'Sri Lanka',
        ],
        'Sinhala' => [
            'id' => 'slpa-head-office-si',
            'name' => 'ශ්‍රී ලංකා වරාය අධිකාරිය',
            'organization_head' => 'කළමනාකරු',
            'address_line_1' => 'ශ්‍රී ලංකා වරාය අධිකාරිය',
            'address_line_2' => 'අංක 19, චෛත්‍ය පාර, කොළඹ 01',
            'address_line_3' => 'ශ්‍රී ලංකාව',
        ],
    ],
];
