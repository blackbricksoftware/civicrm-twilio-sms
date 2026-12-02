<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * A setting or provider field is missing or malformed. The message names the
 * setting, never its value.
 */
final class ConfigurationException extends \RuntimeException {}
