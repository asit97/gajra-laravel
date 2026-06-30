#!/bin/bash
# ─────────────────────────────────────────────────────────────────────────────
# deploy-db.sh
# Dumps local gajra_local MySQL database and imports it into Railway MySQL.
# Run this ONCE from your Mac before first deploy, or any time you want to
# sync local data to Railway.
#
# Usage:
#   chmod +x deploy-db.sh   (first time only)
#   ./deploy-db.sh
# ─────────────────────────────────────────────────────────────────────────────

# ── LOCAL MySQL credentials ──────────────────────────────────────────────────
LOCAL_USER="fkdev"
LOCAL_PASS="fkdev_local_pw"
LOCAL_DB="gajra_local"

# ── RAILWAY MySQL credentials ────────────────────────────────────────────────
# Get these from Railway → MySQL service → Variables tab
RAILWAY_HOST="reseau.proxy.rlwy.net"
RAILWAY_PORT="42626"
RAILWAY_USER="root"
RAILWAY_PASS="mSkalkMFaxGynDHwEHLdRAQpdPMeJzxi"
RAILWAY_DB="railway"

# ── Temp dump file ───────────────────────────────────────────────────────────
DUMP_FILE="/tmp/gajra_railway_dump.sql"

echo ""
echo "======================================================"
echo "  Gajra-Pilot → Railway DB Sync"
echo "======================================================"
echo ""

# Step 1: Dump local database
echo "▶ Step 1/3 — Dumping local database '$LOCAL_DB'..."
mysqldump \
  -u "$LOCAL_USER" \
  -p"$LOCAL_PASS" \
  "$LOCAL_DB" \
  --add-drop-table \
  --add-drop-database \
  --single-transaction \
  --routines \
  --triggers \
  > "$DUMP_FILE"

if [ $? -ne 0 ]; then
  echo "✗ Local dump failed. Check LOCAL_USER / LOCAL_PASS / LOCAL_DB above."
  exit 1
fi

SIZE=$(du -sh "$DUMP_FILE" | cut -f1)
echo "✓ Dump complete — $SIZE written to $DUMP_FILE"
echo ""

# Step 2: Drop all tables in Railway DB first
echo "▶ Step 2/3 — Clearing Railway database '$RAILWAY_DB'..."
mysql \
  -h "$RAILWAY_HOST" \
  -P "$RAILWAY_PORT" \
  -u "$RAILWAY_USER" \
  -p"$RAILWAY_PASS" \
  "$RAILWAY_DB" \
  --ssl-mode=DISABLED \
  --connect-timeout=30 \
  -e "SET FOREIGN_KEY_CHECKS=0; SET @tables = NULL;
      SELECT GROUP_CONCAT('\`', table_name, '\`') INTO @tables
        FROM information_schema.tables
        WHERE table_schema = DATABASE();
      SET @tables = IFNULL(@tables, 'x');
      SET @query = CONCAT('DROP TABLE IF EXISTS ', @tables);
      PREPARE stmt FROM @query;
      EXECUTE stmt;
      DEALLOCATE PREPARE stmt;
      SET FOREIGN_KEY_CHECKS=1;" 2>/dev/null

if [ $? -ne 0 ]; then
  echo "⚠ Could not connect with --ssl-mode=DISABLED, trying --ssl=0 ..."
  mysql \
    -h "$RAILWAY_HOST" \
    -P "$RAILWAY_PORT" \
    -u "$RAILWAY_USER" \
    -p"$RAILWAY_PASS" \
    "$RAILWAY_DB" \
    --ssl=0 \
    --connect-timeout=30 \
    -e "SET FOREIGN_KEY_CHECKS=0; SET @tables = NULL;
        SELECT GROUP_CONCAT('\`', table_name, '\`') INTO @tables
          FROM information_schema.tables
          WHERE table_schema = DATABASE();
        SET @tables = IFNULL(@tables, 'x');
        SET @query = CONCAT('DROP TABLE IF EXISTS ', @tables);
        PREPARE stmt FROM @query;
        EXECUTE stmt;
        DEALLOCATE PREPARE stmt;
        SET FOREIGN_KEY_CHECKS=1;"
fi

echo "✓ Railway database cleared"
echo ""

# Step 3: Import dump into Railway
echo "▶ Step 3/3 — Importing dump into Railway (this takes 3–8 minutes)..."

mysql \
  -h "$RAILWAY_HOST" \
  -P "$RAILWAY_PORT" \
  -u "$RAILWAY_USER" \
  -p"$RAILWAY_PASS" \
  "$RAILWAY_DB" \
  --ssl-mode=DISABLED \
  --connect-timeout=60 \
  < "$DUMP_FILE"

if [ $? -ne 0 ]; then
  echo "⚠ Retrying with --ssl=0 ..."
  mysql \
    -h "$RAILWAY_HOST" \
    -P "$RAILWAY_PORT" \
    -u "$RAILWAY_USER" \
    -p"$RAILWAY_PASS" \
    "$RAILWAY_DB" \
    --ssl=0 \
    --connect-timeout=60 \
    < "$DUMP_FILE"
fi

if [ $? -eq 0 ]; then
  echo ""
  echo "======================================================"
  echo "✓ All done! Database synced to Railway successfully."
  echo "======================================================"
  echo ""
  # Clean up temp file
  rm -f "$DUMP_FILE"
else
  echo ""
  echo "✗ Import failed. Dump file kept at: $DUMP_FILE"
  echo "  Try importing manually:"
  echo "  mysql -h $RAILWAY_HOST -P $RAILWAY_PORT -u $RAILWAY_USER -p$RAILWAY_PASS $RAILWAY_DB --ssl=0 < $DUMP_FILE"
  exit 1
fi
