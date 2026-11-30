<?php
namespace Taphra\Cache;

/*

Taphra (https://github.com/taphra/taphra)

*/

class CacheRules {

  public array $invalidationEvents;
  public int $ttl;

  /**
   * @param array<string, array<mixed>> $invalidationEvents event name => params array.
   *        With empty params, Event::emit() of the event purges the entry;
   *        with params, only Cache::triggerCacheEvent() with the same params does.
   * @param int $ttl Seconds until expiry; 0 means no expiry.
   * @throws \InvalidArgumentException When an event's params are not an array.
   */
  public function __construct(array $invalidationEvents = [], int $ttl = 0) {
    $this->invalidationEvents = self::checkedEvents($invalidationEvents);
    $this->ttl = $ttl;
  }

  /**
   * True only when this rule actually enables caching: a positive TTL or at
   * least one invalidation event. A rule with ttl <= 0 and no events means
   * "do not cache" — which is exactly what getActionCacheRules() returns for
   * an action that has no rule configured. Callers MUST gate caching on this,
   * not merely on the object being non-null; otherwise every view/element is
   * cached forever (ttl 0 == no expiry) and serves stale output.
   */
  public function isActive(): bool {
    return $this->ttl > 0 || $this->invalidationEvents !== [];
  }

  /** Stop purging on $event; a no-op when it is not listed. */
  public function removeInvalidationEvent(string $event): void {
    if (isset($this->invalidationEvents[$event])) {
      unset($this->invalidationEvents[$event]);
    }
  }

  /**
   * Purge on $event with $params (see the constructor; [] for any emit of
   * the event), replacing any params already set for it.
   *
   * @param array<mixed> $params
   */
  public function setInvalidationEvent(string $event, array $params = []): void {
    $this->invalidationEvents[$event] = $params;
  }

  /**
   * Replace both the invalidation events and the TTL.
   *
   * @param array<string, array<mixed>> $events event name => params array, as in the constructor.
   * @throws \InvalidArgumentException When an event's params are not an array.
   */
  public function setRules(array $events, int $ttl): void {
    $this->invalidationEvents = self::checkedEvents($events);
    $this->ttl = $ttl;
  }

  /**
   * $events unchanged when every value is a params array, the form
   * Cache::triggerCacheEvent() hashes with the event name.
   *
   * @param  array<mixed> $events
   * @return array<string, array<mixed>>
   * @throws \InvalidArgumentException naming the first event whose params are not an array.
   */
  private static function checkedEvents(array $events): array {
    foreach ($events as $event => $params) {
      if (!is_array($params)) {
        throw new \InvalidArgumentException(
          "Cache invalidation event '$event' needs an array of params ([] for none), got "
          . get_debug_type($params) . '. List events as name => params.'
        );
      }
    }
    return $events;
  }

  /** @return array<string, array<mixed>> event name => params. */
  public function getInvalidationEvents(): array {
    return $this->invalidationEvents;
  }

  /** Seconds until expiry; 0 means no expiry. */
  public function getTtl(): int {
    return $this->ttl;
  }

  /** Set the expiry in seconds; 0 means no expiry. */
  public function setTtl(int $ttl): void {
    $this->ttl = $ttl;
  }

}
