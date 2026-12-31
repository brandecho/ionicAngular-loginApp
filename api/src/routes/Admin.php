<?php
declare(strict_types=1);

final class Admin {
  // Member columns an admin may edit.
  private const MEMBER_EDITABLE = [
    'first_name', 'last_name', 'preferred_name', 'email', 'phone', 'vip_number',
    'tier', 'application_status', 'over_21', 'relationship_status',
    'employer', 'industry', 'job_title', 'is_business_owner',
    'favorite_foods', 'favorite_restaurants', 'preferred_beverages', 'dietary_restrictions',
    'favorite_wine_spirits', 'preferred_seating', 'preferred_atmosphere', 'music', 'smoking',
    'special_occasions', 'hospitality_details', 'what_makes_vip', 'do_not_share',
    'additional_notes', 'consent_share_with_venues',
    'total_spent', 'total_tips', 'visits_this_year', 'member_since',
  ];
  private const VENUE_EDITABLE = [
    'name', 'type', 'address', 'neighborhood', 'city', 'lat', 'lng',
    'geofence_radius', 'tier_required', 'status',
  ];

  // ---------------- members ----------------
  public static function listMembers(): void {
    requireAdmin();
    $rows = Db::all(
      'SELECT id, first_name, last_name, email, phone, tier, application_status, member_since, created_at
       FROM members ORDER BY created_at DESC'
    );
    Response::json($rows);
  }

  public static function getMember(string $id): void {
    requireAdmin();
    $m = Db::one('SELECT * FROM members WHERE id = :id', ['id' => $id]);
    if (!$m) Response::error('not found', 404);
    Response::json($m);
  }

  public static function updateMember(string $id): void {
    requireAdmin();
    $b = body();
    $set = []; $params = ['id' => $id];
    foreach (self::MEMBER_EDITABLE as $c) {
      if (array_key_exists($c, $b)) { $set[] = "$c = :$c"; $params[$c] = $b[$c]; }
    }
    if (!$set) Response::error('no editable fields', 400);
    Db::run('UPDATE members SET ' . implode(', ', $set) . ' WHERE id = :id', $params);
    Response::json(Db::one('SELECT * FROM members WHERE id = :id', ['id' => $id]));
  }

  // ---------------- venues ----------------
  public static function listVenues(): void {
    requireAdmin();
    Response::json(Db::all('SELECT * FROM venues ORDER BY name'));
  }

  public static function createVenue(): void {
    requireAdmin();
    $b = body();
    if (empty($b['name'])) Response::error('name is required', 400);
    $id = uuid4();
    $cols = ['id' => $id];
    foreach (self::VENUE_EDITABLE as $c) {
      if (array_key_exists($c, $b)) $cols[$c] = $b[$c];
    }
    if (empty($cols['status'])) $cols['status'] = 'active';
    $names = array_keys($cols);
    $sql = 'INSERT INTO venues (' . implode(', ', $names) . ') VALUES (' .
           implode(', ', array_map(fn($c) => ":$c", $names)) . ')';
    Db::run($sql, $cols);
    Response::json(Db::one('SELECT * FROM venues WHERE id = :id', ['id' => $id]), 201);
  }

  public static function updateVenue(string $id): void {
    requireAdmin();
    $b = body();
    $set = []; $params = ['id' => $id];
    foreach (self::VENUE_EDITABLE as $c) {
      if (array_key_exists($c, $b)) { $set[] = "$c = :$c"; $params[$c] = $b[$c]; }
    }
    if (!$set) Response::error('no editable fields', 400);
    Db::run('UPDATE venues SET ' . implode(', ', $set) . ' WHERE id = :id', $params);
    Response::json(Db::one('SELECT * FROM venues WHERE id = :id', ['id' => $id]));
  }

  // ---------------- who can go where, and who gets alerted ----------------

  /** GET /api/admin/members/{id}/venues — ids of venues this member may enter. */
  public static function memberVenues(string $id): void {
    requireAdmin();
    $rows = Db::all('SELECT venue_id FROM member_venue_access WHERE member_id = :m', ['m' => $id]);
    Response::json(array_column($rows, 'venue_id'));
  }

  /** PUT /api/admin/members/{id}/venues {venueIds:[...]} — replace the member's access list. */
  public static function setMemberVenues(string $id): void {
    requireAdmin();
    $ids = body()['venueIds'] ?? null;
    if (!is_array($ids)) Response::error('venueIds must be a list', 400);
    if (!Db::one('SELECT id FROM members WHERE id = :id', ['id' => $id])) Response::error('not found', 404);
    $pdo = Db::pdo();
    $pdo->beginTransaction();
    Db::run('DELETE FROM member_venue_access WHERE member_id = :m', ['m' => $id]);
    foreach (array_unique($ids) as $v) {
      // SELECT keeps out ids that aren't real venues.
      Db::run('INSERT INTO member_venue_access (member_id, venue_id) SELECT :m, id FROM venues WHERE id = :v',
        ['m' => $id, 'v' => (string) $v]);
    }
    $pdo->commit();
    self::memberVenues($id);
  }

  /** GET /api/admin/venues/{id}/team — the people alerted when a VIP is near. */
  public static function venueTeam(string $id): void {
    requireAdmin();
    Response::json(Arrivals::team($id));
  }

  /** POST /api/admin/venues/{id}/team {name,email,phone,password,role} — new owner/manager login. */
  public static function addTeamMember(string $id): void {
    requireAdmin();
    if (!Db::one('SELECT id FROM venues WHERE id = :id', ['id' => $id])) Response::error('venue not found', 404);
    $b = body();
    $name = trim((string) ($b['name'] ?? ''));
    $email = trim((string) ($b['email'] ?? ''));
    $password = (string) ($b['password'] ?? '');
    $role = $b['role'] ?? 'manager';
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) Response::error('a name and valid email are required', 400);
    if (strlen($password) < 8) Response::error('password must be at least 8 characters', 400);
    if (!in_array($role, ['owner', 'manager'], true)) Response::error('role must be owner or manager', 400);
    if (Db::one('SELECT id FROM accounts WHERE email = :e', ['e' => $email])) Response::error('that email already has an account', 409);
    Db::run(
      'INSERT INTO accounts (id, role, name, email, phone, password_hash, venue_id)
       VALUES (:id, :role, :name, :email, :phone, :hash, :v)',
      ['id' => uuid4(), 'role' => $role, 'name' => $name, 'email' => $email,
       'phone' => trim((string) ($b['phone'] ?? '')) ?: null,
       'hash' => password_hash($password, PASSWORD_BCRYPT), 'v' => $id]
    );
    Response::json(Arrivals::team($id), 201);
  }

  /** POST /api/admin/venues/{id}/test-alert — check push setup without anyone walking anywhere. */
  public static function testAlert(string $id): void {
    requireAdmin();
    $venue = Db::one('SELECT * FROM venues WHERE id = :id', ['id' => $id]);
    if (!$venue) Response::error('venue not found', 404);
    Response::json(Arrivals::alertTeam($venue, 'Test alert',
      "This is a test from My VIP Clubs for {$venue['name']}.",
      ['screen' => 'venue-portal', 'venueId' => $id], uuid4()));
  }
}
