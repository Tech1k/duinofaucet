<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2020-2026 Tech1k

//ini_set('display_errors', '1');
//ini_set('display_startup_errors', '1');
//error_reporting(E_ALL);

include_once("config.php");

$display_form = "";
$nextclaim = date('Y-m-d H:i:s', strtotime('+12 hours'));

$db_file = $db_file ?? "db/duinofaucet.db"; // set in config.php; fallback keeps it working
$db        = new SQLite3($db_file);
$db->busyTimeout(5000); // wait, don't error, when another request holds the write lock
$tableName = "magi_payouts";
$fetchData = fetch_data($db, $tableName);
function fetch_data($db, $tableName)
{
    if (empty($db)) {
        $msg = "Database connection error";
    } else {
        $query      = $db->prepare("SELECT id,payout_amount,payout_address,timestamp,transaction_id FROM magi_payouts WHERE payout_amount>0 AND transaction_id IS NOT NULL ORDER BY id DESC LIMIT 25");
        $result     = $query->execute();

        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }

        if (count($rows) > 0) {
            $msg = $rows;
        } else {
            $msg = "No data found or other errors have occurred.";
        }
    }
    return $msg;
}

// Determine the client IP. Only CF-Connecting-IP (set by Cloudflare) and REMOTE_ADDR
// are trusted. Client-IP / X-Forwarded-For are attacker-spoofable and must not be used
// for rate limiting. NOTE: the origin must be firewalled to Cloudflare's IP ranges,
// otherwise CF-Connecting-IP can be forged by hitting the origin directly.
if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP'];
} else {
    $ip = $_SERVER['REMOTE_ADDR'];
}

$ip = hash('sha256', $ip);

$active_err = "";

// Get balance
$balance_url = 'https://magi.duinocoin.com/balances/faucet';
$http_ctx = stream_context_create(['http' => ['timeout' => 10]]); // applies to https too
$json = @file_get_contents($balance_url, false, $http_ctx);
$table = json_decode($json, true);
$magi_balance = $table["result"]["balance"]["balance"];

if ($magi_balance < 0.5) {
    $display_form = "display: none;";

    $active_err = <<<_ERROR_OUT_OF_COINS
    <div class="panel panel-default">
        <div class="card">
            <header class="card-header" style="background-color: #3a3f44;">
            <p class="title is-size-5 card-header-title" style="color: #e1e1e1 !important;">
                Error - Out of Coins
            </p>
            </header>
            <div class="card-content">
            <div class="content">
                <span>The faucet is running low on coins. Please consider donating some Magi (XMG) to <strong>faucet</strong> to keep the faucet running!<br/>This could also be an API issue, try reloading the page or visiting later.</span>
            </div>
            </div>
        </div>
    </div>
_ERROR_OUT_OF_COINS;
} else {

    if($_SERVER["REQUEST_METHOD"] == "POST") {

        // Check captcha
        if(isset($_POST['cf-turnstile-response']) && !empty($_POST['cf-turnstile-response'])) {

            $secret = $turnstile_secret;
            $remote_addr = !empty($_SERVER['HTTP_CF_CONNECTING_IP']) ? $_SERVER['HTTP_CF_CONNECTING_IP'] : $_SERVER['REMOTE_ADDR'];
            $cf_url = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
            $token = $_POST['cf-turnstile-response'];

            $data = array(
                "secret" => $secret,
                "response" => $token,
                "remoteip" => $remote_addr
            );

            $curl = curl_init();

            curl_setopt($curl, CURLOPT_URL, $cf_url);
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, $data);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($curl, CURLOPT_TIMEOUT, 10);

            $response = curl_exec($curl);
            curl_close($curl);


            $response = json_decode($response, true);
            // Fail closed: only pass when Cloudflare explicitly confirms success.
            $turnstileSuccess = is_array($response) && (($response['success'] ?? false) === true);

            if ($turnstileSuccess) {

                $username = trim($_POST["username"] ?? "");
                if($username === "") {
                    $active_err = <<<_USERNAME_ERROR
                    <div class="panel panel-default">
                        <div class="card">
                            <header class="card-header" style="background-color: #3a3f44;">
                            <p class="title is-size-5 card-header-title" style="color: #e1e1e1 !important;">
                                Error - No Username
                            </p>
                            </header>
                            <div class="card-content">
                            <div class="content">
                                <span>Please enter your username and try again.</span>
                            </div>
                            </div>
                        </div>
                    </div>
        _USERNAME_ERROR;
                }

                if(!empty($username)) {
// Calculate timestamp 720 minutes ago (12 hours)
$timeINT = date('Y-m-d H:i:s', strtotime('-720 minutes'));

// Check and reserve in one transaction so two concurrent requests can't both
// pass the rate-limit check and pay out twice.
$db->exec('BEGIN IMMEDIATE');

$stmt = $db->prepare("SELECT * FROM magi_payouts WHERE (payout_address = :username AND timestamp >= :timeINT) OR (ip_address = :ip AND timestamp >= :timeINT) LIMIT 1");
$stmt->bindValue(':username', $username, SQLITE3_TEXT);
$stmt->bindValue(':ip', $ip, SQLITE3_TEXT);
$stmt->bindValue(':timeINT', $timeINT, SQLITE3_TEXT);

$result = $stmt->execute();

// Check if there's a result
$row = $result->fetchArray(SQLITE3_ASSOC);

                    if($row === false) {

                        $display_form = "display: none;";

                        // Insert the row before sending, with a null transaction_id.
                        // It still counts for the rate-limit check, so a concurrent
                        // request is blocked.
                        $timestamp = date('Y-m-d H:i:s', time());
                        $stmt = $db->prepare("INSERT INTO magi_payouts (payout_amount, payout_address, transaction_id, ip_address, timestamp) VALUES (?, ?, NULL, ?, ?)");
                        $reserved = false;
                        if ($stmt) {
                            $stmt->bindValue(1, $magi_payout_amount, SQLITE3_TEXT);
                            $stmt->bindValue(2, $username, SQLITE3_TEXT);
                            $stmt->bindValue(3, $ip, SQLITE3_TEXT);
                            $stmt->bindValue(4, $timestamp, SQLITE3_TEXT);
                            $reserved = ($stmt->execute() !== false);
                        }
                        $reservation_id = $db->lastInsertRowID();

                        if (!$reserved || $reservation_id <= 0) {
                            // Could not record the claim (e.g. DB not writable). Do NOT
                            // send: without a recorded row the rate limit can't hold, so
                            // refuse rather than pay out unmetered.
                            $db->exec('ROLLBACK');
                            $active_err = <<<_ERROR
                            <div class="panel panel-default">
                                <div class="card">
                                    <header class="card-header" style="background-color: #3a3f44;">
                                    <p class="title is-size-5 card-header-title" style="color: #e1e1e1 !important;">
                                        Faucet Error
                                    </p>
                                    </header>
                                    <div class="card-content">
                                    <div class="content">
                                        <span>The faucet is temporarily unable to process claims. Please try again in a little while.</span>
                                    </div>
                                    </div>
                                </div>
                            </div>
        _ERROR;
                        } else {
                        $db->exec('COMMIT'); // release the write lock before the network call

                        $magi_message = rawurlencode($magi_message);

                        $send_magi = "https://magi.duinocoin.com/transaction?username=" . rawurlencode($magi_faucet_user) . "&password=" . rawurlencode($magi_faucet_pass) . "&recipient=" . rawurlencode($username) . "&amount=" . $magi_payout_amount . "&memo=" . $magi_message;

                        // Attempt to send Magi (XMG)
                        $json = @file_get_contents($send_magi, false, $http_ctx);
                        $sendresult = $json !== false ? json_decode($json, true) : null;
                        // Authoritative only when the API returned a parseable response with a
                        // success flag. A network error/timeout/garbage body is indeterminate:
                        // the payout may or may not have happened.
                        $authoritative = is_array($sendresult) && array_key_exists('success', $sendresult);
                        $is_success = $authoritative && ($sendresult["success"] == true);

                        if ($is_success) {

                            $txid = substr($sendresult["result"] ?? '', 34);

                            // Set the transaction id and bump the totals together.
                            $db->exec('BEGIN IMMEDIATE');

                            $stmt = $db->prepare("UPDATE magi_payouts SET transaction_id = :txid WHERE id = :id");
                            $stmt->bindValue(':txid', $txid, SQLITE3_TEXT);
                            $stmt->bindValue(':id', $reservation_id, SQLITE3_INTEGER);
                            $stmt->execute();

                            // Running totals, kept separately so row purges don't affect them.
                            $stmt = $db->prepare("INSERT INTO counters (coin, total_payouts, total_sent) VALUES ('XMG', 1, :amt) ON CONFLICT(coin) DO UPDATE SET total_payouts = total_payouts + 1, total_sent = total_sent + :amt");
                            $stmt->bindValue(':amt', $magi_payout_amount, SQLITE3_FLOAT);
                            $stmt->execute();

                            // Refresh today's rollup for the 30-day chart.
                            $today = date('Y-m-d');
                            $stmt = $db->prepare("INSERT OR REPLACE INTO daily_stats (date, coin, claims, amount_sent, unique_users) SELECT :today, 'XMG', COUNT(*), COALESCE(SUM(payout_amount), 0), COUNT(DISTINCT payout_address) FROM magi_payouts WHERE payout_amount > 0 AND transaction_id IS NOT NULL AND substr(timestamp, 1, 10) = :today");
                            $stmt->bindValue(':today', $today, SQLITE3_TEXT);
                            $stmt->execute();

                            if ($db->exec('COMMIT') === false) {
                                error_log("Faucet: payout sent but DB finalize failed (reservation {$reservation_id}, txid {$txid}); reconcile manually.");
                            }

                            $username_safe = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
                            $txid_safe = htmlspecialchars($txid, ENT_QUOTES, 'UTF-8');

                            $active_err = <<<_ERROR
                            <div class="panel panel-default">
                                <div class="card">
                                    <header class="card-header" style="background-color: #3a3f44;">
                                    <p class="title is-size-5 card-header-title" style="color: #e1e1e1 !important;">
                                        Transaction Status
                                    </p>
                                    </header>
                                    <div class="card-content">
                                    <div class="content">
                                        <span>
                                            $magi_payout_amount_feeless XMG has been sent to $username_safe
                                            <br/>
                                            TX: <a href="https://magi.duinocoin.com/?search=$txid_safe" target="_blank"><b>$txid_safe</b></a>
                                        </span>
                                        <br/><br/>
                                        <span>Remember to come back and claim again in 12 hours!</span>
                                    </div>
                                    </div>
                                </div>
                            </div>
        _ERROR;
                        } elseif ($authoritative) {
                            // The API explicitly rejected the transaction (no funds moved):
                            // release the reservation so the user can retry.
                            $stmt = $db->prepare("DELETE FROM magi_payouts WHERE id = :id");
                            $stmt->bindValue(':id', $reservation_id, SQLITE3_INTEGER);
                            $stmt->execute();

                            $active_err = <<<_ERROR
                            <div class="panel panel-default">
                                <div class="card">
                                    <header class="card-header" style="background-color: #3a3f44;">
                                    <p class="title is-size-5 card-header-title" style="color: #e1e1e1 !important;">
                                        Faucet Error
                                    </p>
                                    </header>
                                    <div class="card-content">
                                    <div class="content">
                                        <span>There seems to be an error with the faucet or with the username you entered. Please make sure the capitalization and spelling of your username is correct!</span>
                                    </div>
                                    </div>
                                </div>
                            </div>
        _ERROR;
                        } else {
                            // Indeterminate result (timeout, dropped connection, unparseable
                            // response): the payout may or may not have gone through. Keep the
                            // reservation (transaction_id stays NULL) so the 12h rate limit still
                            // holds and we never risk a double payout.
                            $active_err = <<<_ERROR
                            <div class="panel panel-default">
                                <div class="card">
                                    <header class="card-header" style="background-color: #3a3f44;">
                                    <p class="title is-size-5 card-header-title" style="color: #e1e1e1 !important;">
                                        Transaction Status Unknown
                                    </p>
                                    </header>
                                    <div class="card-content">
                                    <div class="content">
                                        <span>We could not confirm whether your claim went through. Please check your wallet and the explorer in a few minutes before trying again. If the coins do not arrive, contact us.</span>
                                    </div>
                                    </div>
                                </div>
                            </div>
        _ERROR;
                        }
                        } // end: claim row recorded, safe to have sent
                    } else {
                        // Already claimed within set time
                        $db->exec('ROLLBACK'); // release the write lock; nothing reserved
                        $display_form = "display: none;";

                        //$get_nextclaim = mysqli_fetch_assoc(mysqli_query($conn, "SELECT DATE_FORMAT(DATE_ADD(NOW(), INTERVAL 720 MINUTE), '%m/%d/%Y %r') AS nextclaim FROM `duinofaucet`.`magi_payouts` WHERE payout_address='$username' OR ip_address='$ip' ORDER BY id DESC LIMIT 1"));
                        $stmt = $db->prepare("SELECT timestamp FROM magi_payouts WHERE payout_address = :username OR ip_address = :ip ORDER BY id DESC LIMIT 1");
                        $stmt->bindValue(':username', $username, SQLITE3_TEXT);
                        $stmt->bindValue(':ip', $ip, SQLITE3_TEXT);
                        $result = $stmt->execute();
                        
                        $row = $result->fetchArray(SQLITE3_ASSOC);
                        
                        if ($row) {
                            $timestamp = strtotime($row['timestamp']);
                            $nextclaim = date('m/d/Y, h:i:s A', strtotime('+720 minutes', $timestamp));
                        } else {
                            $nextclaim = 'No data found'; // Or handle this case as needed
                        }
                        
                        
                        //                        $get_nextclaim = mysqli_fetch_assoc(mysqli_query($conn, "SELECT DATE_FORMAT(DATE_ADD(timestamp, INTERVAL 720 MINUTE), '%m/%d/%Y %r') AS nextclaim  FROM `duinofaucet`.`magi_payouts` WHERE payout_address='$username' OR ip_address='$ip'  ORDER BY id DESC LIMIT 1"));
                          //                      $nextclaim = $get_nextclaim['nextclaim'];

                        $active_err = <<<_ACTIVE
                        <div class="panel panel-default">
                            <div class="card">
                                <header class="card-header" style="background-color: #3a3f44;">
                                <p class="title is-size-5 card-header-title" style="color: #e1e1e1 !important;">
                                    Already Claimed
                                </p>
                                </header>
                                <div class="card-content">
                                <div class="content">
                                    <span>It seems that you have already claimed from the faucet once within the last 12 hours or are using an alt account. Please try again later or <a href="mailto:hello@tech1k.com"><b>contact us</b></a> if you think this is an error.<br/><br/>You may claim again in <label id="nextclaim_time"></label> or at <label class="utc_next">$nextclaim UTC</label></span>
                                </div>
                                </div>
                            </div>
                        </div>
        _ACTIVE;
                    }
                }
            } else {
            $active_err = <<<_CAPTCHAERR
            <div class="panel panel-default">
                <div class="card">
                    <header class="card-header" style="background-color: #3a3f44;">
                    <p class="title is-size-5 card-header-title" style="color: #e1e1e1 !important;">
                        Captcha Error
                    </p>
                    </header>
                    <div class="card-content">
                    <div class="content">
                        <span>You must complete the captcha, this is so that we can reduce bot and spam attacks on our faucet.</span>
                    </div>
                    </div>
                </div>
            </div>
    _CAPTCHAERR;
            }
    } else {
        $active_err = <<<_CAPTCHAERR
        <div class="panel panel-default">
            <div class="card">
                <header class="card-header" style="background-color: #3a3f44;">
                <p class="title is-size-5 card-header-title" style="color: #e1e1e1 !important;">
                    Captcha Error
                </p>
                </header>
                <div class="card-content">
                <div class="content">
                    <span>You must complete the captcha, this is so that we can reduce bot and spam attacks on our faucet.</span>
                </div>
                </div>
            </div>
        </div>
    _CAPTCHAERR;
    }
    }
}


// Headline totals come from the cumulative counters table, so they stay correct
// even after old raw rows are purged.
$row = $db->querySingle("SELECT total_payouts, total_sent FROM counters WHERE coin = 'XMG'", true);
$total_sent = $row ? round($row['total_sent'], 2) : 0;
$total_payouts = $row ? (int) $row['total_payouts'] : 0;


// Format nextclaim for countdown
$nextclaim_datetime = $nextclaim;
$nextclaim_timestamp = strtotime($nextclaim_datetime);
$nextclaim_iso = date('c', $nextclaim_timestamp);



// 30-day chart data, read from the daily_stats rollup.
$thirtyDaysAgo = date('Y-m-d', strtotime('-30 days'));
$stmt = $db->prepare("SELECT date, claims, amount_sent, unique_users FROM daily_stats WHERE coin = 'XMG' AND date >= :since ORDER BY date ASC");

// Build the per-day series for the chart from the rollup rows.
$claimsPerDay = array();
$amountSentPerDay = array();
$uniqueUsersPerDay = array();

if ($stmt) { // empty chart instead of a fatal if daily_stats isn't there yet
    $stmt->bindValue(':since', $thirtyDaysAgo, SQLITE3_TEXT);
    $result = $stmt->execute();
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $claimsPerDay[$row['date']] = (int) $row['claims'];
        $amountSentPerDay[$row['date']] = (float) $row['amount_sent'];
        $uniqueUsersPerDay[$row['date']] = (int) $row['unique_users'];
    }
}

// Convert data to JSON for use in JavaScript
$claimsDataJSON = json_encode($claimsPerDay);
$amountSentDataJSON = json_encode($amountSentPerDay);
$uniqueUsersDataJSON = json_encode($uniqueUsersPerDay);
?>

<!DOCTYPE html>
<html lang="en">
    <head>
        <title>DuinoFaucet | Magi (XMG) Faucet</title>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <link rel="icon" href="https://faucet.duinocoin.com/assets/images/magi.png" type="image/png" />
        <link rel="shortcut icon" href="https://faucet.duinocoin.com/assets/images/magi.png" type="image/png" />
        <meta name="description" content="Get free Magi (XMG) at DuinoFaucet. Claim 0.1 XMG every 12 hours!">
        <meta name="keywords" content="magi, magicoin, magi faucet, xmg, duinocoin faucet, duinocoin, duco, duco faucet, crypto faucet, duino, duino faucet">
        <meta name="robots" content="index, follow">
        <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
        <meta name="theme-color" content="#c5c5c5">
        <link rel="canonical" href="https://faucet.duinocoin.com/magi" />

        <meta name="twitter:card" content="summary_large_image" />
        <meta name="twitter:title" content="DuinoFaucet | Magi (XMG) Faucet" />
        <meta name="twitter:description" content="Get free Magi (XMG) at DuinoFaucet. Claim 0.1 XMG every 12 hours!" />
        <meta name="twitter:image" content="https://faucet.duinocoin.com/assets/images/og-banner.png" />

        <meta property="og:image" content="https://faucet.duinocoin.com/assets/images/og-banner.png">
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">
        <meta property="og:description" content="Get free Magi (XMG) at DuinoFaucet. Claim 0.1 XMG every 12 hours!">
        <meta property="og:title" content="DuinoFaucet | Magi (XMG) Faucet">
        <meta property="og:site_name" content="DuinoFaucet">
        <meta property="og:url" content="https://faucet.duinocoin.com/magi">

        <!-- Cookie banner -->
        <script type="text/javascript" id="cookieinfo" src="https://faucet.duinocoin.com/assets/js/cookies.min.js"></script>

        <!-- CSS -->
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bulma@0.9.3/css/bulma.min.css">
        <link rel="stylesheet" type="text/css" href="https://cdn.jsdelivr.net/npm/bulma-pageloader@0.3.0/dist/css/bulma-pageloader.min.css">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@creativebulma/bulma-divider@1.1.0/dist/bulma-divider.min.css">
        <link rel="preload" href="https://faucet.duinocoin.com/assets/css/style.css?v=3" as="style">
        <link rel="stylesheet" type="text/css" href="https://faucet.duinocoin.com/assets/css/style.css?v=3">


        <link rel="preload" href="https://faucet.duinocoin.com/assets/js/all.min.js" as="script">
        <script src="https://faucet.duinocoin.com/assets/js/all.min.js"></script>
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
        <link rel="preload" href="https://faucet.duinocoin.com/assets/js/chart.js" as="script">
        <script src="https://faucet.duinocoin.com/assets/js/chart.js"></script>

        <noscript>
            It appears that your Javascript is disabled. This page needs Javascript activated to work.
            <style>
                div {
                    display:none;
                }
                nav {
                    display:none;
                }
                .navbar {
                    display:none;
                }
                footer {
                    display:none;
                }
            </style>
        </noscript>

        <style>
            .chart-height {
                height: 300px; /* Default height for larger screens */
            }

            @media (max-width: 768px) {
                .is-full-mobile {
                    height: 400px; /* Adjusted height for mobile devices */
                }
            }
        </style>
   </head>
    <body>
        <div id="pageloader" class="pageloader is-active is-primary is-bottom-to-top">
            <span class="title">DuinoFaucet</span>
        </div>
        <nav class="navbar" role="navigation" aria-label="main navigation">
            <div class="navbar-brand">
                <a class="navbar-item" href="/">
                    <picture>
                        <source srcset="assets/images/duinofaucet-banner.png" media="(prefers-color-scheme: dark)">
                        <source srcset="assets/images/duinofaucet-banner-light.png" media="(prefers-color-scheme: light)">
                        <img src="assets/images/duinofaucet-banner.png" height="172" alt="DuinoFaucet">
                    </picture>
                </a>
                <a role="button" class="navbar-burger" aria-label="menu" aria-expanded="false" data-target="navbar">
                    <span aria-hidden="true"></span><span aria-hidden="true"></span><span aria-hidden="true"></span>
                </a>
            </div>
            <div id="navbar" class="navbar-menu">
                <div class="navbar-start">
                    <a class="navbar-item" href="https://duinocoin.com">
                        Duinocoin Website
                    </a>
                    <a class="navbar-item" href="https://explorer.duinocoin.com">
                        Network stats & explorer
                    </a>
                </div>
                <div class="navbar-end">
                    <div class="navbar-item has-dropdown is-hoverable">
                        <a class="navbar-link">
                            <svg class="svg-inline--fa fa-faucet fa-w-16" style="margin-right: 5px;" aria-hidden="true" focusable="false" data-prefix="fa" data-icon="faucet" role="img" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512" data-fa-i2svg=""><path fill="currentColor" d="M352,256H313.39c-15.71-13.44-35.46-23.07-57.39-28V180.44l-32-3.38-32,3.38V228c-21.93,5-41.68,14.6-57.39,28H16A16,16,0,0,0,0,272v96a16,16,0,0,0,16,16h92.79C129.38,421.73,173,448,224,448s94.62-26.27,115.21-64H352a32,32,0,0,1,32,32,32,32,0,0,0,32,32h64a32,32,0,0,0,32-32A160,160,0,0,0,352,256ZM81.59,159.91l142.41-15,142.41,15c9.42,1,17.59-6.81,17.59-16.8V112.89c0-10-8.17-17.8-17.59-16.81L256,107.74V80a16,16,0,0,0-16-16H208a16,16,0,0,0-16,16v27.74L81.59,96.08C72.17,95.09,64,102.9,64,112.89v30.22C64,153.1,72.17,160.91,81.59,159.91Z"></path></svg><!-- <i class="fa fa-faucet" style="margin-right: 5px"></i> -->Faucets
                        </a>
                        <div class="navbar-dropdown">
                            <a class="navbar-item" href="https://faucet.duinocoin.com/duinocoin">
                                <span>
                                    <img class="is-rounded" src="https://faucet.duinocoin.com/assets/images/duinocoin.png" style="max-width: 16px;margin-right: 5px;" alt="Duino-Coin">Duino-Coin
                                </span>
                            </a>
                            <a class="navbar-item" href="https://faucet.duinocoin.com/magi">
                                <span>
                                    <img class="is-rounded" src="https://faucet.duinocoin.com/assets/images/magi.png" style="max-width: 16px;margin-right: 5px;" alt="Magi (XMG)">Magi (XMG)
                                </span>
                            </a>
                        </div>
                    </div>
                    <a class="navbar-item" href="https://faucet.duinocoin.com/about">
                        <i class="fa fa-question" style="margin-right: 5px"></i>About
                    </a>
                </div>
            </div>
        </nav>

        <br/><br/>

        <div class="container section">

            <span class="title is-size-3 has-icon" style="margin-bottom: 0em !important;">
                <img src="https://faucet.duinocoin.com/assets/images/magi.png" alt="Magi (XMG)" style="height: 28px; display: inline-block; vertical-align: middle; padding-right: 5px;">
                <span>Magi (XMG) Faucet</span>
            </span>

            <br/><br/>

            <div class="panel panel-default">
                <div class="card">
                    <header class="card-header" style="background-color: #3a3f44;">
                      <p class="title is-size-5 card-header-title" style="color: #e1e1e1 !important;">
                        Faucet Statistics
                      </p>
                    </header>
                    <div class="card-content">
                      <div class="content">
                        <span>Balance: <strong><?php echo $magi_balance; ?></strong> XMG</span><br/>
                        <span>Total Sent: <strong><?php echo $total_sent; ?></strong> XMG</span><br/>
                        <span>Total Payouts: <strong><?php echo $total_payouts; ?></strong></span><br/>
                        <span>Payout Amount: <strong><?php echo $magi_payout_amount_feeless; ?></strong> XMG</span><br/><br/>
                        <span>You may claim XMG once every 12 hours.</span>
                      </div>
                    </div>
                </div>
            </div>

            <style>
                #username.input::placeholder {
                    color: rgb(105, 105, 105);
                }

                @media (prefers-color-scheme: dark) {
                    #username {
                        background-color: #272727!important;
                    }
                }
            </style>


            <div style="<?php echo $display_form; ?>">
                <form method="post" action="">
                    <div class="input-group input-group-sm">
                        <p class="control has-icons-left has-icons-right">
                            <input class="input" id="username" name="username" type="text" value="" placeholder="Your Magi wallet address (starts with 9 or webwallet username)" required>
                            <span class="icon is-small is-left">
                                <img src="https://faucet.duinocoin.com/assets/images/magi.png" alt="Magi (XMG)" style="height: 1.5em;">
                            </span>
                        </p>
                    </div>
                    <label style="margin-top: 10px;">By using the faucet, you agree to our <a href="https://faucet.duinocoin.com/legal#terms" target="_blank" style="color: grey;"><u>Terms and Conditions</u></a> and <a href="https://faucet.duinocoin.com/legal#privacy" target="_blank" style="color: grey;"><u>Privacy Policy</u></a></label>.
                    <div class="margintop" id="captcha" style="margin-top: 15px; margin-bottom: 10px;">
                        <div class="cf-turnstile" data-sitekey="<?php echo htmlspecialchars($turnstile_sitekey, ENT_QUOTES, 'UTF-8'); ?>" data-callback="javascriptCallback" data-theme="auto"></div>
                    </div>
                    <input class="button is-primary" id="send" name="claim" type="submit" value="Send XMG" />
                </form>
            </div>

            <span class="help-block"><?php echo $active_err; ?></span>

            <br/><br/>

    <div class="panel panel-default">
        <div class="card">
            <header class="card-header" style="background-color: #3a3f44;">
                <p class="title is-size-5 card-header-title" style="color: #e1e1e1 !important;">
                Magi Links
                </p>
            </header>
            <div class="card-content">
                <div class="content">
                    <strong><i class="fa fa-globe"></i> Website: </strong> <a href="https://m-core.org" target="_blank">m-core.org</a><br/>
                    <strong><i class="fa fa-search"></i> Explorer 1: </strong> <a href="https://magi.duinocoin.com/#down" target="_blank">magi.duinocoin.com</a><br/>
                    <strong><i class="fa fa-search"></i> Explorer 2: </strong> <a href="https://chainz.cryptoid.info/xmg/" target="_blank">chainz.cryptoid.info/xmg</a><br/>
                    <strong><i class="fab fa-twitter"></i> Twitter: </strong> <a href="https://twitter.com/CoinMagi" target="_blank">@CoinMagi</a><br/>
                    <strong><i class="fab fa-github"></i> GitHub: </strong> <a href="https://github.com/m-pays/magi" target="_blank">m-pays/magi</a><br/>
                </div>
            </div>
        </div>
    </div>


            <div class="panel panel-default">
                <div class="card">
                    <header class="card-header" style="background-color: #3a3f44;">
                      <p class="title is-size-5 card-header-title" style="color: #e1e1e1 !important;">
                        FAQs
                      </p>
                    </header>
                    <div class="card-content">
                        <div class="content">
                            <strong>How do I use the faucet?</strong>
                            <p>To use the faucet, you simply enter your Magi wallet address (starts with 9) or you can use your Magi webwallet username, agree with the <a href="https://faucet.duinocoin.com/legal"><b>Terms and Conditions</b></a>, then click "Send XMG".</p>
                            <br/>
                            <strong>How does the faucet work?</strong>
                            <p>The faucet automatically sends you 0.1 XMG after you click the submit button. You can claim from the faucet once every 12 hours.</p>
                            <br/>
                            <strong>Why don't I see the coins in my wallet or on the explorer?</strong>
                            <p>Sometimes the network can be slow with propagating transactions and the explorer could be running a bit behind. Give it a few minutes and you should be able to see the XMG in your wallet (assuming you entered the correct address or username) and on the explorer. If this is not the case, please feel free to contact me <a href="mailto:hello@tech1k.com"><b>here</b></a>.</p>
                            <br/>
                            <strong>The captcha isn't working. What should I do?</strong>
                            <p>This site is protected with an invisible captcha, but you may see one occasionally. If you see a captcha and experience an issue, it can happen for many reasons. Usually, the captcha could fail if you're using a VPN or ad blocker, unsupported or out-of-date browser.</p>
                        </div>
                    </div>
                </div>
            </div>


<div class="panel panel-default">
    <div class="card">
        <header class="card-header" style="background-color: #3a3f44;">
            <p class="title is-size-5 card-header-title" style="color: #e1e1e1 !important;">
            Faucet Stats Chart
            </p>
        </header>

        <div class="card-content">
            <div class="content">

<div class="columns is-centered">
    <div class="column is-8">
        <canvas id="stats_chart" class="chart-height is-full-mobile"></canvas>
    </div>
</div>

<script>
    var claimsData = <?php echo $claimsDataJSON; ?>;
    var uniqueUsersData = <?php echo $uniqueUsersDataJSON; ?>;
    var amountSentData = <?php echo $amountSentDataJSON; ?>;

    var labels = Object.keys(claimsData);
    var faucetclaims = Object.values(claimsData);
    var uniqueusers = Object.values(uniqueUsersData);
    var amountSentValues = Object.values(amountSentData);

    var ctx = document.getElementById('stats_chart').getContext('2d');
    var chart = new Chart(ctx, {
        type: 'line',
        data: {
            labels: labels,
            datasets: [{
                label: 'XMG Sent',
                data: amountSentValues,
                borderColor: 'rgba(255, 102, 153, 1)',
                backgroundColor: 'rgba(255, 240, 245, 0.1)',
                borderWidth: 1,
                pointRadius: 3,
                fill: true,
                yAxisID: 'y2'
            }, {
                label: 'Faucet Claims',
                data: faucetclaims,
                borderColor: 'rgba(50, 150, 250, 1)',
                backgroundColor: 'rgba(75, 192, 192, 0.1)',
                borderWidth: 1,
                pointRadius: 3,
                fill: true
            }, {
                label: 'Unique Users',
                data: uniqueusers,
                borderColor: 'rgba(100, 200, 100, 1)',
                backgroundColor: 'rgba(160, 220, 160, 0.1)',
                borderWidth: 1,
                pointRadius: 3,
                fill: true
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                title: {
                    display: true,
                    text: 'Magi (XMG) Faucet 30-Day Claims Chart',
                    font: {
                        size: 16
                    }
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    title: {
                        display: true,
                        text: 'Total Claims / Users'
                    }
                },
                y2: {
                    position: 'right',
                    beginAtZero: true,
                    title: {
                        display: true,
                        text: 'XMG Sent'
                    }
                }
            }
        }

    });
</script>
</div></div></div></div>

            <div class="panel panel-default">
                <div class="card">

                    <header class="card-header" style="background-color: #3a3f44;">
                        <p class="title is-size-5 card-header-title" style="color: #e1e1e1 !important;">
                          Last 25 Transactions
                        </p>
                      </header>
                    <div class="columns is-multiline">

                        <div class="column is-full">
                            <div class="box">
                                <div class="panel-body panel-pad">
                                    <div class="panel-body">
                                        <div class="row">
                                            <div class="table-container" style="width: 100%;">
                                                <table class="table">
                                                    <thead>
                                                      <tr>
                                                        <th>Username</th>
                                                        <th>Amount</th>
                                                        <th>Date</th>
                                                        <th>TX hash</th>
                                                      </tr>
                                                      </thead>
                                                    <tbody>
                                                        <?php
                                                            if(is_array($fetchData)){
                                                                $id=1;
                                                                foreach($fetchData as $data){
                                                        ?>
                                                        <tr>
                                                            <td><?php echo htmlspecialchars($data['payout_address'] ?? '', ENT_QUOTES, 'UTF-8'); ?></td>
                                                            <td><?php echo ($data['payout_amount'] ?? 0) - $magi_fee_amount; ?> XMG</td>
                                                            <td><?php echo date('m/d/Y, h:i:s A', strtotime($data['timestamp']??'')); ?></td>
                                                            <td><strong><a href="https://magi.duinocoin.com/?search=<?php echo rawurlencode($data['transaction_id'] ?? ''); ?>" target="_blank" class="tx_link"><?php echo htmlspecialchars($data['transaction_id'] ?? '', ENT_QUOTES, 'UTF-8'); ?></a></strong></td>
                                                        </tr>
                                                        <?php
                                                            $id++;}}else{ ?>
                                                        <tr>
                                                            <td colspan="4">
                                                        <?php echo $fetchData; ?>
                                                        </td>
                                                        </tr>
                                                        <?php
                                                        }?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>


        </div>
        <br/><br/><br/><br/><br/>
        <style>
            @media (prefers-color-scheme: light) {
                #site_link {
                    color: #272727!important;
                }
                #copyright {
                    color: #252525!important;
                }
            }

            @media (prefers-color-scheme: dark) {
                #site_link {
                    color: lightgrey!important;
                }
                #copyright {
                    color: darkgrey;
                }
            }
        </style>
        <!-- FOOTER -->
        <footer class="footer">
            <div class="footercontent content has-text-centered has-text-white">
                <div class="footercontent content has-text-centered has-text-black">
                    <a class="mr-4 is-inline-block is-size-5" id="site_link" href="https://faucet.duinocoin.com/about">
                        About
                    </a>
                    <a class="mr-4 is-inline-block is-size-5" id="site_link" href="https://faucet.duinocoin.com/contact">
                        Contact
                    </a>
                    <a class="mr-4 is-inline-block is-size-5" id="site_link" href="https://faucet.duinocoin.com/legal">
                        Legal
                    </a>
                    <br/><br/>
                    <picture>
                        <source srcset="assets/images/duinofaucet-banner.png" media="(prefers-color-scheme: dark)">
                        <source srcset="assets/images/duinofaucet-banner-light.png" media="(prefers-color-scheme: light)">
                        <img src="assets/images/duinofaucet-banner.png" style="max-width: 256px;" alt="DuinoFaucet">
                    </picture>
                    <p id="copyright">Copyright © 2020 - 2026 <b><a href="https://tech1k.com">Tech1k</a></b> &middot; <a href="https://github.com/Tech1k/faucet.duinocoin.com" target="_blank" rel="noopener">Source</a></p>
                </div>
            </div>
        </footer>
    </body>
</html>

<script>
    let pageloader = document.getElementById("pageloader"); // PAGE LOAGER
    pageloader.setAttribute('class', "pageloader is-active is-primary is-bottom-to-top"); // Before page is loaded
    window.addEventListener('load', function() {
        pageloader.setAttribute('class', "pageloader is-primary is-bottom-to-top"); // After page is loaded
    });

    document.addEventListener('DOMContentLoaded', () => { // HAMBURGER MENU
        const $navbarBurgers = Array.prototype.slice.call(document.querySelectorAll('.navbar-burger'), 0);
        if ($navbarBurgers.length > 0) {
            $navbarBurgers.forEach(el => { // Add a click event on each of burger menus
                el.addEventListener('click', () => {
                    const target = el.dataset.target; // Get the target from the "data-target" attribute
                    const $target = document.getElementById(target);
                    el.classList.toggle('is-active'); // Toggle the "is-active" class on both the "navbar-burger" and the "navbar-menu"
                    $target.classList.toggle('is-active');
                });
            });
        }
    });
</script>


<script>
var countDownDate = new Date("<?php echo $nextclaim_iso ?>").getTime();

var x = setInterval(function() {

var el = document.getElementById("nextclaim_time");
if (!el) { clearInterval(x); return; } // only present on the "already claimed" view

var now = new Date().getTime();

var distance = countDownDate - now;

var days = Math.floor(distance / (1000 * 60 * 60 * 24));
var hours = Math.floor((distance % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
var minutes = Math.floor((distance % (1000 * 60 * 60)) / (1000 * 60));
var seconds = Math.floor((distance % (1000 * 60)) / 1000);

el.innerHTML = hours + ":" + minutes + ":" + seconds;

if (distance < 0) {
    clearInterval(x);
    el.innerHTML = "(you may claim again)";
}
}, 1000);
</script>


<script>
var timezone = new Intl.DateTimeFormat(undefined, { timeZoneName: 'short' })
    .formatToParts(new Date()).find(function (p) { return p.type === 'timeZoneName'; }).value;
document.querySelectorAll(".utc_next").forEach(
    function (i) {
        i.innerText = new Date(i.innerText).toLocaleString() + " " + timezone;
    }
);
</script>


<script>
    if ( window.history.replaceState ) {
        window.history.replaceState( null, null, window.location.href );
    }
</script>

<script>
(function () {
    var form = document.querySelector('form');
    var btn  = document.getElementById('send');
    if (!form) return;

    var wantSubmit = false;
    var original = btn ? btn.value : '';

    // Turnstile calls this (data-callback) once it has a token. Only submit if the
    // user actually asked to, so an automatic solve doesn't submit on page load.
    window.javascriptCallback = function () {
        if (wantSubmit) form.submit();
    };

    form.addEventListener('submit', function (e) {
        var resp = form.querySelector('[name="cf-turnstile-response"]');
        if (resp && resp.value) {
            if (btn) btn.setAttribute('disabled', 'disabled'); // guard against double submit
            return; // token already present, let the submit through
        }
        // No token yet: don't submit an empty captcha (the "too fast" case). Wait
        // for the callback above, which submits once Turnstile finishes.
        e.preventDefault();
        wantSubmit = true;
        if (btn) { btn.setAttribute('disabled', 'disabled'); btn.value = 'Verifying...'; }
        if (window.turnstile && typeof turnstile.execute === 'function') {
            try { turnstile.execute(); } catch (err) {}
        }
        // If Turnstile doesn't return a token, re-enable so the user isn't stuck.
        setTimeout(function () {
            if (wantSubmit && btn) { wantSubmit = false; btn.removeAttribute('disabled'); btn.value = original; }
        }, 10000);
    });
})();
</script>
