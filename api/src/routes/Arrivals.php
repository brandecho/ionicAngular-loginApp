<?php
declare(strict_types=1);

/**
 * VIP arrivals: a member's phone reports crossing a venue's geofence (or the
 * member taps "I'm here"), and the venue's team is alerted.
 *
 * The phone only says "I'm at this venue". Everything that matters — is this
 * member approved, do they have access here, did they opt in, was the team
 * already told, who is on the team — is decided on the server.
 */
final class Arrivals {
  private const TIER_NAMES = [
    'silver' => 'Silver', 'gold' => 'Gold', 'platinum' => 'Platinum',
    'black' => 'Black', 'noir' => 'Copper',
  ];

  // ---------------------------------------------------------------- member side

  /** POST /api/members/me/arrival-alerts — opt in; returns the phone's geofence token. */
  public static function enable(): void {
    $auth = requireAuth();
    if (empty($auth['memberId'])) Response::error('members only', 403);
    Db::run('UPDATE members SET arrival_alerts = 1 WHERE id = :id', ['id' => $auth['memberId']]);
    // The phone reports crossings long after the 7-day login has expired, so it
    // gets its own token that can ONLY report arrivals (requireAuth rejects it).
    $token = Jwt::sign(
      ['sub' => $auth['sub'], 'memberId' => $auth['memberId'], 'scope' => 'arrival'],
      60 * 60 * 24 * 180
    );
    Response::json(['enabled' => true, 'token' => $token, 'venues' => self::venuesFor($auth['memberId'])]);
  }

  /** DELETE /api/members/me/arrival-alerts — opt out. */
  public static function disable(): void {
    $auth = requireAuth();
    if (empty($auth['memberId'])) Response::error('members only', 403);
    Db::run('UPDATE members SET arrival_alerts = 0 WHERE id = :id', ['id' => $auth['memberId']]);
    Response::json(['enabled' => false]);
  }

  /** GET /api/members/me/venues — venues this member is on the list for. */
  public static function myVenues(): void {
    $auth = requireAuth();
    if (empty($auth['memberId'])) Response::error('members only', 403);
    Response::json(self::venuesFor($auth['memberId']));
  }

  private static function venuesFor(string $memberId): array {
    return Db::all(
      "SELECT v.* FROM venues v JOIN member_venue_access a ON a.venue_id = v.id
       WHERE a.member_id = :m AND v.status = 'active' ORDER BY v.name",
      ['m' => $memberId]
    );
  }

  /**
   * POST /api/arrivals
   *   geofence plugin: {identifier, transition, time(ms), ...}
   *   "I'm here" tap:  {venueId}
   *
   * Always answers 200 once authenticated, even when no alert goes out: the
   * phone retries anything else, and a retry would never change the outcome.
   */
  public static function report(): void {
    $token = bearerToken();
    $claims = $token ? Jwt::verify($token) : null;
    if (!$claims || empty($claims['memberId'])) Response::error('unauthorized', 401);
    $scope = $claims['scope'] ?? null;
    if ($scope !== null && $scope !== 'arrival') Response::error('unauthorized', 401);

    $b = body();
    $auto = isset($b['transition']);
    // The background token may only make geofence reports, not "I'm here" taps.
    if ($scope === 'arrival' && !$auto) self::skip('not_a_geofence_report');
    if ($auto && $b['transition'] !== 'enter') self::skip('not_an_entry');
    $venueId = (string) ($auto ? ($b['identifier'] ?? '') : ($b['venueId'] ?? ''));
    $kind = $auto ? 'nearby' : 'arrived';

    // A phone with no signal delivers the crossing late; don't alert on old news.
    if ($auto && !empty($b['time'])) {
      $ageSeconds = time() - (int) ($b['time'] / 1000);
      if ($ageSeconds > 60 * (int) cfg('arrival_max_age_minutes', 10)) self::skip('too_old');
    }

    $member = Db::one('SELECT * FROM members WHERE id = :id', ['id' => $claims['memberId']]);
    if (!$member) self::skip('no_member');
    if ($member['application_status'] !== 'approved') self::skip('not_approved');
    if ($auto && !(int) $member['arrival_alerts']) self::skip('opted_out');
    $venue = Db::one(
      "SELECT v.* FROM venues v JOIN member_venue_access a ON a.venue_id = v.id
       WHERE v.id = :v AND a.member_id = :m AND v.status = 'active'",
      ['v' => $venueId, 'm' => $member['id']]
    );
    if (!$venue) self::skip('no_access');

    // One arrival per visit. The lock stops two simultaneous reports both alerting.
    $lock = 'arr:' . md5($member['id'] . $venueId);
    Db::one('SELECT GET_LOCK(:l, 5) AS ok', ['l' => $lock]);
    $visit = Db::one(
      'SELECT id, kind FROM arrivals WHERE member_id = :m AND venue_id = :v
         AND created_at > DATE_SUB(NOW(), INTERVAL :mins MINUTE)
       ORDER BY created_at DESC LIMIT 1',
      ['m' => $member['id'], 'v' => $venueId, 'mins' => (int) cfg('arrival_cooldown_minutes', 240)]
    );
    if ($visit && ($visit['kind'] === 'arrived' || $kind === 'nearby')) {
      Db::one('SELECT RELEASE_LOCK(:l) AS ok', ['l' => $lock]);
      self::skip('already_alerted', $visit['id']);
    }
    if ($visit) {
      $id = $visit['id'];
      Db::run("UPDATE arrivals SET kind = 'arrived', arrived_at = NOW() WHERE id = :id", ['id' => $id]);
    } else {
      $id = uuid4();
      Db::run(
        'INSERT INTO arrivals (id, member_id, venue_id, kind, arrived_at)
         VALUES (:id, :m, :v, :k, ' . ($kind === 'arrived' ? 'NOW()' : 'NULL') . ')',
        ['id' => $id, 'm' => $member['id'], 'v' => $venueId, 'k' => $kind]
      );
    }
    Db::one('SELECT RELEASE_LOCK(:l) AS ok', ['l' => $lock]);

    // Lock screens are public: name and level only. Preferences are behind the tap.
    $who = self::displayName($member);
    $level = self::TIER_NAMES[$member['tier'] ?? ''] ?? null;
    $label = $level ? "$who ($level member)" : $who;
    $title = $kind === 'arrived' ? 'VIP is here' : 'VIP nearby';
    $text = $kind === 'arrived' ? "$label just arrived at {$venue['name']}."
                                : "$label is close to {$venue['name']}.";
    $result = self::alertTeam($venue, $title, $text,
      ['screen' => 'arrival', 'arrivalId' => $id, 'venueId' => $venueId], "$id-$kind");

    Response::json(['ok' => true, 'arrivalId' => $id, 'kind' => $kind] + $result);
  }

  private static function skip(string $reason, ?string $arrivalId = null): void {
    Response::json(['ok' => true, 'alerted' => false, 'reason' => $reason, 'arrivalId' => $arrivalId]);
  }

  // ------------------------------------------------------------------ the group

  /** Everyone who should hear about a VIP at this venue. */
  public static function team(string $venueId): array {
    return Db::all(
      "SELECT DISTINCT a.id, a.name, a.email, a.phone, a.role FROM accounts a
       LEFT JOIN staff_memberships s
         ON s.account_id = a.id AND s.venue_id = :v1 AND s.status = 'approved'
       WHERE (a.venue_id = :v2 AND a.role IN ('owner','manager'))
          OR (a.role = 'staff' AND s.id IS NOT NULL)
       ORDER BY a.name",
      ['v1' => $venueId, 'v2' => $venueId]
    );
  }

  /** Inbox entry + push to the team; falls back to SMS if the push didn't go. */
  public static function alertTeam(
    array $venue, string $title, string $text, array $data, string $transactionId
  ): array {
    $team = self::team($venue['id']);
    Db::run(
      "INSERT INTO notifications (id, audience_kind, audience_id, type, title, body, deep_link)
       VALUES (:id, 'venue', :v, 'vip_arriving', :t, :b, :l)",
      ['id' => uuid4(), 'v' => $venue['id'], 't' => $title, 'b' => $text,
       'l' => isset($data['arrivalId']) ? "/arrival/{$data['arrivalId']}" : null]
    );
    if (!$team) return ['alerted' => false, 'reason' => 'no_team'];

    $push = Pushwoosh::send(array_column($team, 'id'), $title, $text, $data, $transactionId);
    if ($push['sent']) {
      $reached = count($team) - count($push['unknown'] ?? []);
      return ['alerted' => true, 'via' => 'push', 'people' => $reached];
    }
    $texts = 0;
    foreach ($team as $p) {
      if (empty($p['phone'])) continue;
      if (Twilio::send($p['phone'], "My VIP Clubs: $text", 'vip_arriving')['sent']) $texts++;
    }
    if ($texts) return ['alerted' => true, 'via' => 'sms', 'people' => $texts];
    return ['alerted' => false, 'reason' => 'push_' . ($push['reason'] ?? 'failed')];
  }

  // ----------------------------------------------------------------- venue side

  /** Stop unless the signed-in account works at this venue (checked live, not from the token). */
  private static function requireTeam(string $venueId): void {
    $auth = requireAuth();
    if (($auth['role'] ?? '') === 'admin') return;
    if (!in_array($auth['sub'], array_column(self::team($venueId), 'id'), true)) {
      Response::error('not on this venue\'s team', 403);
    }
  }

  /** GET /api/venues/{id}/arrivals — tonight's VIPs. */
  public static function forVenue(string $venueId): void {
    self::requireTeam($venueId);
    $rows = Db::all(
      'SELECT r.id AS arrival_id, r.kind, r.welcomed_at,
              TIMESTAMPDIFF(MINUTE, r.created_at, NOW()) AS minutes_ago, m.*
       FROM arrivals r JOIN members m ON m.id = r.member_id
       WHERE r.venue_id = :v AND r.created_at > DATE_SUB(NOW(), INTERVAL 12 HOUR)
       ORDER BY r.created_at DESC',
      ['v' => $venueId]
    );
    Response::json(array_map([self::class, 'card'], $rows));
  }

  /** GET /api/arrivals/{id} — one VIP's card (opened from the push). */
  public static function get(string $id): void {
    Response::json(self::card(self::loadForTeam($id)));
  }

  /** POST /api/arrivals/{id}/welcome */
  public static function welcome(string $id): void {
    self::loadForTeam($id);
    Db::run('UPDATE arrivals SET welcomed_at = COALESCE(welcomed_at, NOW()) WHERE id = :id', ['id' => $id]);
    Response::json(self::card(self::loadForTeam($id)));
  }

  private static function loadForTeam(string $id): array {
    requireAuth();
    $row = Db::one(
      'SELECT r.id AS arrival_id, r.venue_id, v.name AS venue_name, r.kind, r.welcomed_at,
              TIMESTAMPDIFF(MINUTE, r.created_at, NOW()) AS minutes_ago, m.*
       FROM arrivals r JOIN members m ON m.id = r.member_id JOIN venues v ON v.id = r.venue_id
       WHERE r.id = :id',
      ['id' => $id]
    );
    if (!$row) Response::error('not found', 404);
    self::requireTeam($row['venue_id']);
    return $row;
  }

  /** Only what a venue may see. Contact details, address and spend never leave the server. */
  private static function card(array $m): array {
    $card = [
      'arrivalId' => $m['arrival_id'],
      'venueId' => $m['venue_id'] ?? null,
      'venueName' => $m['venue_name'] ?? null,
      'kind' => $m['kind'],
      'minutesAgo' => (int) $m['minutes_ago'],
      'welcomed' => $m['welcomed_at'] !== null,
      'name' => self::displayName($m),
      'tier' => $m['tier'],
      'photoUrl' => $m['membership_photo_url'],
      'sharing' => self::sharesPreferences($m),
      'preferences' => null,
    ];
    if ($card['sharing']) {
      $card['preferences'] = [
        'beverages' => $m['preferred_beverages'],
        'spirits' => $m['favorite_wine_spirits'],
        'food' => $m['favorite_foods'],
        'dietary' => $m['dietary_restrictions'],
        'seating' => $m['preferred_seating'],
        'atmosphere' => $m['preferred_atmosphere'],
        'music' => $m['music'],
        'smoking' => $m['smoking'],
        'hospitality' => $m['hospitality_details'],
      ];
    }
    return $card;
  }

  /**
   * Preferences need a clear yes. "Do not share" is free text we can't apply
   * field by field, so if the member wrote anything there we hold them all back.
   */
  private static function sharesPreferences(array $m): bool {
    if (!(int) $m['consent_share_with_venues']) return false;
    $dns = strtolower(trim((string) $m['do_not_share'], " \t\n\r.!"));
    return in_array($dns, ['', 'no', 'none', 'nothing', 'n/a', 'na'], true);
  }

  private static function displayName(array $m): string {
    $first = trim((string) ($m['preferred_name'] ?: $m['first_name']));
    return trim($first . ' ' . $m['last_name']);
  }
}
