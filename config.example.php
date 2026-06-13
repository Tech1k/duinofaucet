<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2020-2026 Tech1k

// -----------------------------------------------------------------------------
// DuinoFaucet configuration sample.
//
// Copy this file to `config.php` and fill in real values. `config.php` is
// git-ignored and must not be committed; it holds the faucet wallet
// credentials and the Turnstile secret.
// -----------------------------------------------------------------------------

date_default_timezone_set('UTC'); // store and show all timestamps in UTC

// Duino-Coin (DUCO)
$duco_payout_amount = 1;                      // Amount sent per claim
$duco_faucet_user   = "faucet";               // Faucet wallet username
$duco_faucet_pass   = "CHANGE_ME";            // Faucet wallet password
$duco_message       = "Duino-Coin Faucet at faucet.duinocoin.com";

// Magi (XMG)
$magi_payout_amount         = 0.105;          // Amount debited (includes fee)
$magi_payout_amount_feeless = 0.1;            // Amount the user actually receives
$magi_fee_amount            = 0.005;          // Network/transaction fee
$magi_faucet_user           = "faucet";       // Faucet wallet username
$magi_faucet_pass           = "CHANGE_ME";    // Faucet wallet password
$magi_message               = "Magi Faucet at faucet.duinocoin.com";

// Cloudflare Turnstile (captcha) - keys from the Turnstile dashboard. The site
// key is public (rendered into the HTML); the secret must stay private.
$turnstile_sitekey = "CHANGE_ME";
$turnstile_secret  = "CHANGE_ME";

// SQLite database path (relative to the web root)
$db_file = "db/duinofaucet.db";
?>
