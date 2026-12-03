<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake;

/**
 * Stands in for CiviCRM's crypto.registry service (Civi\Crypto\CryptoRegistry)
 * with the same key lookup rules: keys are found by ID or by tag, and the
 * lowest weight wins.
 *
 * Like CryptoRegistry::createDefaultRegistry(), it holds a plain-text CRED
 * key of last resort, the site's CRED keys in order (the first is the one
 * values are encrypted with), and a SIGN key that is never the right choice
 * for stored secrets.
 */
class FakeCryptoRegistry {

  public const LAST_WEIGHT = 32768;

  /** @var array<string, array{id: string, suite: string, tags: string[], weight: int}> */
  public array $keys = [];

  /**
   * @param string|null $current the current CRED key ID; NULL for a site
   *   without one, where values are stored in plain text
   * @param string[] $others further CRED key IDs the site still has
   */
  public function __construct(?string $current, array $others = []) {
    $this->keys['plain0'] = ['id' => 'plain0', 'suite' => 'plain', 'tags' => ['CRED'], 'weight' => self::LAST_WEIGHT];
    $credKeys = array_values(array_unique(array_merge([$current ?? 'plain'], $others)));
    foreach ($credKeys as $weight => $id) {
      $this->keys[$id] = ['id' => $id, 'suite' => $id === 'plain' ? 'plain' : 'aes-cbc', 'tags' => ['CRED'], 'weight' => $weight];
    }
    $this->keys['sign1'] = ['id' => 'sign1', 'suite' => 'jwt-hs256', 'tags' => ['SIGN'], 'weight' => -1];
  }

  /**
   * @param string|string[] $keyIds key IDs or tags; the first that matches wins
   */
  public function findKey(string|array $keyIds): array {
    foreach ((array) $keyIds as $keyIdOrTag) {
      if (isset($this->keys[$keyIdOrTag])) {
        return $this->keys[$keyIdOrTag];
      }
      $match = NULL;
      $matchWeight = self::LAST_WEIGHT;
      foreach ($this->keys as $key) {
        if (in_array($keyIdOrTag, $key['tags'], TRUE) && $key['weight'] <= $matchWeight) {
          $match = $key;
          $matchWeight = $key['weight'];
        }
      }
      if ($match !== NULL) {
        return $match;
      }
    }
    throw new \RuntimeException('Failed to find key by ID or tag (' . implode(' ', (array) $keyIds) . ')');
  }

  /**
   * @return array<string, array> the keys with $keyTag, keyed by ID, lowest weight first
   */
  public function findKeysByTag(string $keyTag): array {
    $keys = array_filter($this->keys, fn(array $key): bool => in_array($keyTag, $key['tags'], TRUE));
    uasort($keys, fn(array $a, array $b): int => $a['weight'] <=> $b['weight']);
    return $keys;
  }

}
