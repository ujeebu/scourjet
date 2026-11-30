<?php
namespace Taphra;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * Date and time utility helpers.
 */
class DateTimeUtils extends TaphraObject {

  /**
   * Return a human-readable relative date string ("2 hours ago", "one day ago", …).
   *
   * Supports an optional timezone identifier (e.g. 'America/New_York',
   * 'Europe/Paris'). When omitted the server's default timezone is used.
   *
   *   DateTimeUtils::getRelativeDate('2024-03-01 10:00:00');
   *   DateTimeUtils::getRelativeDate('2024-03-01 10:00:00', '', 'America/New_York');
   *
   * The returned string is passed through L10n::tr() for localisation.
   *
   * @param string $date       Input date string (anything strtotime() accepts)
   * @param string $relativeTo Compare against this date instead of now (optional)
   * @param string $timezone   PHP timezone identifier (optional)
   * @return string
   */
  static function getRelativeDate($date, $relativeTo = '', $timezone = '') {
    $tz = null;
    if ($timezone !== '') {
      try {
        $tz = new \DateTimeZone($timezone);
      } catch (\Exception $e) {
        $tz = null;
      }
    }

    $time = strtotime($date);

    if ($relativeTo !== '') {
      $relTime = strtotime($relativeTo);
      if ($tz) {
        // Adjust for timezone offset relative to UTC
        $offset = $tz->getOffset(new \DateTime('@' . $time));
        $time    += $offset;
        $relTime += $tz->getOffset(new \DateTime('@' . $relTime));
      }
      $diff = $relTime - $time;
    } else {
      if ($tz) {
        $now    = new \DateTime('now', $tz);
        $diff   = $now->getTimestamp() - $time;
      } else {
        $diff = time() - $time;
      }
    }

    $thresholds = array(
      '60'          => 'second',   // < 1 minute
      '3600'        => 'minute',   // < 1 hour
      '86400'       => 'hour',     // < 1 day
      '604800'      => 'day',      // < 1 week
      '2592000'     => 'week',     // < 30 days
      '31536000'    => 'month',    // < 1 year
      '31536000000' => 'year',     // < 1000 years
    );

    $prev       = false;
    $expression = '';

    foreach ($thresholds as $threshold => $unit) {
      if ($diff < (int) $threshold) {
        if ($prev) {
          $count = (int) round($diff / $prev['t']);
          if ($count < 2) {
            $expression = 'one ' . $unit . ' ago';
          } elseif ($unit === 'day') {
            $expression = 'Last ' . date('l', $time);
          } else {
            $plural     = \Taphra\Framework::getInstance()->getInflector()->pluralize($unit);
            $expression = $count . ' ' . $plural . ' ago';
          }
        } else {
          $expression = $diff === 1 ? 'a ' . $unit . ' ago' : 'a few seconds ago';
        }
        break;
      }
      $prev = array('t' => (int) $threshold, 'unit' => $unit);
    }

    return $expression !== '' ? L10n::tr($expression) : '';
  }

}
