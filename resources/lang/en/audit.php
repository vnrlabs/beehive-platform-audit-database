<?php

declare(strict_types=1);

return [
    'scope_required' => 'An authorized tenant and resource scope is required to inspect audit entries.',
    'invalid_page' => 'Request a positive page number and between 1 and 100 audit entries per page.',
    'invalid_option_limit' => 'Request between 1 and 100 audit filter options.',
    'invalid_option_search' => 'Search with up to 255 valid UTF-8 characters and no null bytes.',
    'invalid_metadata' => 'The stored audit metadata is invalid.',
    'invalid_actor' => 'The stored audit actor must have both a type and an identifier.',
    'catalogue_required' => 'A valid permission catalogue is required to inspect audit entries.',
    'publisher_required' => 'An audit entry requires a package publisher.',
    'invalid_identifier' => 'Audit identifiers must be nonempty UTF-8 values of up to 255 characters.',
    'write_failed' => 'The audit entry could not be written.',
    'invalid_connection' => 'Configure a valid audit database connection name.',
    'invalid_changes' => 'The stored audit field-change snapshot is invalid.',
];
