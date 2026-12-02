<?php
declare(strict_types = 1);

use CRM_Twiliosms_ExtensionUtil as E;

/**
 * The provider's entry in the "SMS Provider Name" option list, which is what
 * makes it selectable when adding an SMS provider. Managed by CiviCRM:
 * deactivated when the extension is disabled, removed when it is uninstalled.
 */
return [
  [
    'name' => 'OptionValue_sms_provider_name_twiliosms',
    'entity' => 'OptionValue',
    'cleanup' => 'always',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'option_group_id.name' => 'sms_provider_name',
        'name' => 'com.blackbricksoftware.twiliosms',
        'value' => 'com.blackbricksoftware.twiliosms',
        'label' => E::ts('Twilio SMS'),
        'is_active' => TRUE,
        'is_reserved' => TRUE,
      ],
      'match' => ['option_group_id', 'name'],
    ],
  ],
];
