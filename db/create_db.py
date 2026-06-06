# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2020-2026 Tech1k
# Create the DuinoFaucet SQLite database and tables.
# Run from the web root:  python3 db/create_db.py

import os
import sqlite3

db_file = 'db/duinofaucet.db'

# Make sure the db/ directory exists before connecting.
os.makedirs(os.path.dirname(db_file), exist_ok=True)

db = sqlite3.connect(db_file)
cursor = db.cursor()

# Raw payout rows, one table per coin. Columns are stored as text to match the
# live PHP, which binds them as SQLITE3_TEXT.
create_duco = '''
CREATE TABLE IF NOT EXISTS duco_payouts (
    id INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    payout_amount varchar(64) NOT NULL DEFAULT '',
    payout_address varchar(64) NOT NULL DEFAULT '',
    transaction_id varchar(72) DEFAULT NULL,
    ip_address varchar(45) DEFAULT '',
    timestamp datetime DEFAULT NULL
);
'''

create_magi = '''
CREATE TABLE IF NOT EXISTS magi_payouts (
    id INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    payout_amount varchar(64) NOT NULL DEFAULT '',
    payout_address varchar(64) NOT NULL DEFAULT '',
    transaction_id varchar(72) DEFAULT NULL,
    ip_address varchar(45) DEFAULT '',
    timestamp datetime DEFAULT NULL
);
'''

# Optional IP ban list.
create_ban = '''
CREATE TABLE IF NOT EXISTS pf_ban_list (
    ip_address varchar(45) NOT NULL DEFAULT '',
    reason varchar(150) NOT NULL DEFAULT '',
    UNIQUE (ip_address)
);
'''

# Lifetime stats counter, one row per coin ('DUCO', 'XMG'). Kept separate from
# the payout rows so the retention sweep (purge.php) can prune old claims
# without resetting "Total Sent" / "Total Payouts".
create_counters = '''
CREATE TABLE IF NOT EXISTS counters (
    coin varchar(8) NOT NULL PRIMARY KEY,
    total_payouts integer NOT NULL DEFAULT 0,
    total_sent real NOT NULL DEFAULT 0
);
'''

# Per-day rollup that powers the 30-day chart, so the chart survives purging of
# the raw payout rows. Always derived from the rows, never incremented.
create_daily = '''
CREATE TABLE IF NOT EXISTS daily_stats (
    date varchar(10) NOT NULL,
    coin varchar(8) NOT NULL,
    claims integer NOT NULL DEFAULT 0,
    amount_sent real NOT NULL DEFAULT 0,
    unique_users integer NOT NULL DEFAULT 0,
    PRIMARY KEY (date, coin)
);
'''

for stmt in (create_duco, create_magi, create_ban, create_counters, create_daily):
    cursor.execute(stmt)

# Indexes for the rate-limit lookup, which filters on (payout_address OR
# ip_address) within a time window, and for the purge's timestamp range delete.
# Without these both are full table scans on a busy faucet.
indexes = [
    "CREATE INDEX IF NOT EXISTS idx_duco_addr_ts ON duco_payouts(payout_address, timestamp);",
    "CREATE INDEX IF NOT EXISTS idx_duco_ip_ts   ON duco_payouts(ip_address, timestamp);",
    "CREATE INDEX IF NOT EXISTS idx_duco_ts      ON duco_payouts(timestamp);",
    "CREATE INDEX IF NOT EXISTS idx_magi_addr_ts ON magi_payouts(payout_address, timestamp);",
    "CREATE INDEX IF NOT EXISTS idx_magi_ip_ts   ON magi_payouts(ip_address, timestamp);",
    "CREATE INDEX IF NOT EXISTS idx_magi_ts      ON magi_payouts(timestamp);",
]
for stmt in indexes:
    cursor.execute(stmt)

db.commit()
db.close()

print("Database initialized: tables duco_payouts, magi_payouts, pf_ban_list, "
      "counters, daily_stats and indexes created successfully.")
