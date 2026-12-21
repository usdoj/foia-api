<?php

namespace Drupal\foia_raw_data_to_report;

/**
 * Parses brace-delimited lists inside an already decoded request CSV cell.
 */
final class OtherStatuteValues {

  /**
   * Returns trimmed values, or NULL for a malformed list.
   *
   * Commas and double quotes inside braces are literal text.
   */
  public static function parse(string $value): ?array {
    if (!preg_match('/\A\s*\{[^{}]*\}(?:\s*,\s*\{[^{}]*\})*\s*\z/', $value)) {
      return NULL;
    }
    preg_match_all('/\{([^{}]*)\}/', $value, $matches);
    return array_map('trim', $matches[1]);
  }

}
