<?php
declare(strict_types = 1);

/**
 * CiviCRM (and Symfony) classes the code under test refers to, stubbed only
 * as far as the tests need. Each is declared only when the real one is not
 * loaded.
 */

namespace Symfony\Component\EventDispatcher {

  if (!interface_exists(EventSubscriberInterface::class)) {

    interface EventSubscriberInterface {

      public static function getSubscribedEvents();

    }

  }

}

namespace Civi\Core\Event {

  if (!class_exists(GenericHookEvent::class)) {

    /**
     * As CiviCRM's: hook arguments are read and written as properties, by
     * reference, so a listener that changes one changes the caller's value.
     */
    class GenericHookEvent {

      protected array $hookValues = [];

      protected array $hookFieldsFlip = [];

      public static function create(array $params): static {
        $event = new static();
        $event->hookValues = array_values($params);
        $event->hookFieldsFlip = array_flip(array_keys($params));
        return $event;
      }

      public function &__get(string $name): mixed {
        $null = NULL;
        if (!isset($this->hookFieldsFlip[$name])) {
          return $null;
        }
        return $this->hookValues[$this->hookFieldsFlip[$name]];
      }

      public function __set(string $name, mixed $value): void {
        if (isset($this->hookFieldsFlip[$name])) {
          $this->hookValues[$this->hookFieldsFlip[$name]] = $value;
        }
      }

      public function __isset(string $name): bool {
        return isset($this->hookFieldsFlip[$name], $this->hookValues[$this->hookFieldsFlip[$name]]);
      }

    }

  }

  if (!class_exists(PreEvent::class)) {

    /**
     * As CiviCRM's hook_civicrm_pre event: $params is the caller's array, by
     * reference.
     */
    class PreEvent extends GenericHookEvent {

      public $action;

      public $entity;

      public $id;

      public $params;

      public function __construct($action, $entity, $id, &$params) {
        $this->action = $action;
        $this->entity = $entity;
        $this->id = $id;
        $this->params = &$params;
      }

    }

  }

}

namespace {

  if (!class_exists('CRM_Twiliosms_ExtensionUtil')) {

    // phpcs:ignore
    class CRM_Twiliosms_ExtensionUtil {

      public static function ts($text, $params = []): string {
        foreach ($params as $key => $value) {
          if (is_int($key)) {
            $text = str_replace('%' . $key, (string) $value, $text);
          }
        }
        return $text;
      }

    }

  }

  if (!class_exists('Civi')) {

    /**
     * Civi::service() returns what a test put in $services.
     */
    class Civi {

      /** @var array<string, object> */
      public static array $services = [];

      public static function service($id): object {
        return self::$services[$id] ?? throw new \LogicException(sprintf('No "%s" service set up for this test.', $id));
      }

    }

  }

  if (!class_exists('CRM_Core_Exception')) {

    // phpcs:ignore
    class CRM_Core_Exception extends \Exception {

      public function __construct($message, $error_code = 0, $errorData = [], $previous = NULL) {
        parent::__construct((string) $message, (int) $error_code, $previous);
      }

    }

  }

  if (!class_exists('CRM_SMS_Provider')) {

    // phpcs:ignore
    abstract class CRM_SMS_Provider {}

  }

  if (!class_exists('CRM_Core_Session')) {

    /**
     * Records status messages instead of showing them.
     */
    // phpcs:ignore
    class CRM_Core_Session {

      /** @var array<int, array{text: string, title: string, type: string}> */
      public static array $statuses = [];

      public static function setStatus($text, $title = '', $type = 'alert', $options = []): void {
        self::$statuses[] = ['text' => (string) $text, 'title' => (string) $title, 'type' => (string) $type];
      }

    }

  }

}
