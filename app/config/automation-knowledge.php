<?php

return [
    'data_classifications' => [
        'unknown' => 'Unknown — embedding denied',
        'public' => 'Approved public knowledge',
        'approved_internal' => 'Approved internal knowledge',
        'confidential' => 'Confidential — embedding denied',
        'restricted' => 'Restricted — embedding denied',
    ],
    'policy_authorities' => [
        'advisory' => 'Advisory guidance',
        'mandatory' => 'Mandatory policy',
        'prohibited' => 'Prohibited configuration',
    ],
    'environments' => [
        'development' => 'Development',
        'test' => 'Test',
        'staging' => 'Staging',
        'production' => 'Production',
    ],
    'resource_types' => [
        'virtual_machine' => 'Virtual machine',
    ],
    'policy_validators' => [
        'ubuntu_auditd_v1' => 'Ubuntu auditd contract v1',
    ],
    'source_types' => [
        'manual_standard' => 'Manually authored standard',
        'security_policy' => 'Security policy',
        'runbook' => 'Operational runbook',
        'vendor_document' => 'Version-pinned vendor documentation',
        'catalogue_projection' => 'Deterministic platform catalogue',
    ],
];
