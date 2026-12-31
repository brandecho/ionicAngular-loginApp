<?php
declare(strict_types=1);

/**
 * Sends push notifications through the Pushwoosh Messaging API v2 (cURL).
 *
 * Recipients are addressed by User ID, which the app sets to accounts.id at
 * sign-in — so "who gets this" is always decided here, from our own database.
 *
 * Dormant until config.php has a pushwoosh app_code + api_token.
 * Docs: https://docs.pushwoosh.com/developer/api-reference/messaging-api-v2/notify/
 */
final class Pushwoosh {
  public static function configured(): bool {
    $p = cfg('pushwoosh', []);
    return !empty($p['app_code']) && !empty($p['api_token']);
  }

  /**
   * @param string[] $accountIds     accounts.id values to notify
   * @param array    $data           deep-link data the app receives on tap
   * @param string   $transactionId  unique per logical send (Pushwoosh de-dupes on it)
   * @return array{sent:bool,reason?:string,unknown?:array}
   */
  public static function send(
    array $accountIds, string $title, string $text, array $data, string $transactionId
  ): array {
    $accountIds = array_values(array_unique($accountIds));
    if (!$accountIds) return ['sent' => false, 'reason' => 'no_recipients'];
    if (!self::configured()) return ['sent' => false, 'reason' => 'not_configured'];

    $c = cfg('pushwoosh', []);
    $request = [
      'transactional' => [
        'application' => $c['app_code'],
        'platforms' => ['IOS', 'ANDROID'],
        'users' => ['list' => $accountIds],
        'payload' => [
          'content' => ['localized_content' => ['default' => [
            // An arrival alert is worthless an hour later, so let it expire.
            'ios' => ['title' => $title, 'body' => $text, 'time_to_live' => '900s',
                      'interruption_level' => 'active'],
            'android' => ['title' => $title, 'body' => $text, 'time_to_live' => '900s',
                          'priority' => 'PRIORITY_HIGH', 'delivery_priority' => 'HIGH'],
          ]]],
          'custom_data' => $data,
        ],
        'schedule' => ['after' => '0s'],
        'message_type' => 'MESSAGE_TYPE_TRANSACTIONAL',
        'return_unknown_identifiers' => true,
      ],
      'transaction_id' => $transactionId,
    ];

    $base = rtrim($c['base_url'] ?? 'https://api.pushwoosh.com', '/');
    $ch = curl_init("$base/messaging/v2/notify");
    curl_setopt_array($ch, [
      CURLOPT_POST => true,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Authorization: Token ' . $c['api_token'],
      ],
      CURLOPT_POSTFIELDS => json_encode($request),
      CURLOPT_TIMEOUT => 10,
    ]);
    $resp = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    $json = is_string($resp) ? (json_decode($resp, true) ?: []) : [];
    if ($http >= 200 && $http < 300) {
      return ['sent' => true, 'unknown' => $json['result']['unknown_identifiers'] ?? []];
    }
    // "No recipients found" = nobody on this team has signed in on a phone yet.
    $reason = $err ?: ($json['message'] ?? "HTTP $http");
    error_log("[pushwoosh] send failed ($http): $reason");
    return ['sent' => false, 'reason' => $reason];
  }
}
