<?php
namespace Taphra\Cache;

/*

Taphra (http://www.taphra.com)

*/

class CacheRules {

  public array $invalidationEvents;
  public int $ttl;

  public function __construct(array $invalidationEvents = [], int $ttl = 0) {
    $this->invalidationEvents = $invalidationEvents;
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

  public function removeInvalidationEvent(string $event): void {
    if (isset($this->invalidationEvents[$event])) {
      unset($this->invalidationEvents[$event]);
    }
  }

  public function setInvalidationEvent(string $event, mixed $params): void {
    $this->invalidationEvents[$event] = $params;
  }

  public function setRules(array $events, int $ttl): void {
    $this->invalidationEvents = $events;
    $this->ttl = $ttl;
  }

  public function getInvalidationEvents(): array {
    return $this->invalidationEvents;
  }

  public function getTtl(): int {
    return $this->ttl;
  }

  public function setTtl(int $ttl): void {
    $this->ttl = $ttl;
  }

}
