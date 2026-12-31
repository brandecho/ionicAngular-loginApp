-- =====================================================================
--  Migration: VIP arrival alerts (geofencing + push)
--  Run ONCE against your existing myvipclubs_vip database.
--  "Duplicate column name" means it was already applied — safe to ignore.
-- =====================================================================

CREATE TABLE IF NOT EXISTS arrivals (
  id          CHAR(36)   NOT NULL,
  member_id   CHAR(36)   NOT NULL,
  venue_id    CHAR(36)   NOT NULL,
  kind        ENUM('nearby','arrived') NOT NULL,  -- nearby = geofence, arrived = "I'm here"
  created_at  TIMESTAMP  NOT NULL DEFAULT CURRENT_TIMESTAMP,
  arrived_at  DATETIME   NULL,
  welcomed_at DATETIME   NULL,
  PRIMARY KEY (id),
  KEY idx_arrivals_venue (venue_id, created_at),
  KEY idx_arrivals_member (member_id, venue_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE members
  ADD COLUMN arrival_alerts TINYINT(1) NOT NULL DEFAULT 0 AFTER consent_share_with_venues;

-- 250 m is too small to beat someone to the door; start venues at 500 m.
-- Only venues still on the old default change. Adjust any venue in the admin panel.
ALTER TABLE venues ALTER COLUMN geofence_radius SET DEFAULT 500;
UPDATE venues SET geofence_radius = 500 WHERE geofence_radius = 250 OR geofence_radius IS NULL;
