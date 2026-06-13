<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2020-2026 Tech1k

//ini_set('display_errors', '1');
//ini_set('display_startup_errors', '1');
//error_reporting(E_ALL);

include_once("config.php");

$db_file = $db_file ?? "db/duinofaucet.db"; // set in config.php; fallback keeps it working
$db        = new SQLite3($db_file);
$db->busyTimeout(5000);
$tableName = "duco_payouts";
$fetchData = fetch_data($db, $tableName);
function fetch_data($db, $tableName)
{
    if (empty($db)) {
        $msg = "Database connection error";
    } else {
        $query = $db->prepare("SELECT * FROM ( SELECT payout_address,payout_amount,timestamp,transaction_id,'DUCO' as currency FROM duco_payouts WHERE payout_amount>0 AND transaction_id IS NOT NULL UNION ALL SELECT payout_address,payout_amount,timestamp,transaction_id,'XMG' as currency FROM magi_payouts WHERE payout_amount>0 AND transaction_id IS NOT NULL) a ORDER BY timestamp DESC LIMIT 25");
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

$explorer = "";

// Total payouts across both faucets, read from the counters table.
$row = $db->querySingle("SELECT COALESCE(SUM(total_payouts), 0) AS total_payouts FROM counters", true);
$total_payouts = $row ? (int) $row['total_payouts'] : 0;


$date = new DateTime('today');

$current_date = date_create($date->format('d-m-Y'));
//$start_date = date_create('05-08-2023');
$start_date = date_create('24-06-2020');

$days_online = date_diff($start_date, $current_date);
$days_since_start = $days_online->format('%a');

$daily = $total_payouts / $days_since_start;

$est_storage = $total_payouts * 222 / 1048576;




// 30-day chart data, combined across both faucets from the daily_stats rollup.
// Note: unique users are summed per coin, so anyone who claimed both DUCO and
// XMG on the same day is counted twice.
$thirtyDaysAgo = date('Y-m-d', strtotime('-30 days'));
$stmt = $db->prepare("SELECT date, SUM(claims) AS claims, SUM(unique_users) AS unique_users FROM daily_stats WHERE date >= :since GROUP BY date ORDER BY date ASC");

$claimsPerDay = array();
$uniqueUsersPerDay = array();
if ($stmt) { // empty chart instead of a fatal if daily_stats isn't there yet
    $stmt->bindValue(':since', $thirtyDaysAgo, SQLITE3_TEXT);
    $result = $stmt->execute();
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $claimsPerDay[$row['date']] = (int) $row['claims'];
        $uniqueUsersPerDay[$row['date']] = (int) $row['unique_users'];
    }
}

// Convert data to JSON for use in JavaScript
$claimsDataJSON = json_encode($claimsPerDay);
$uniqueUsersDataJSON = json_encode($uniqueUsersPerDay);

?>

<!DOCTYPE html>
<html lang="en">
    <head>
        <title>DuinoFaucet - Duino-Coin and Magi Faucet</title>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <link rel="icon" href="https://faucet.duinocoin.com/assets/images/favicon.png" type="image/png" />
        <link rel="shortcut icon" href="https://faucet.duinocoin.com/assets/images/favicon.png" type="image/png" />
        <meta name="description" content="The official faucet from the Duino-Coin Team, designed to help new and experienced users explore the crypto ecosystem.">
        <meta name="keywords" content="duinocoin faucet, duinocoin, duco, duco faucet, crypto faucet, duino, duino faucet">
        <meta name="robots" content="index, follow">
        <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
        <meta name="theme-color" content="#c5c5c5">
        <link rel="canonical" href="https://faucet.duinocoin.com" />

        <meta name="twitter:card" content="summary_large_image" />
        <meta name="twitter:title" content="DuinoFaucet" />
        <meta name="twitter:description" content="The official faucet from the Duino-Coin Team, designed to help new and experienced users explore the crypto ecosystem." />
        <meta name="twitter:image" content="https://faucet.duinocoin.com/assets/images/og-banner.png" />

        <meta property="og:image" content="https://faucet.duinocoin.com/assets/images/og-banner.png">
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">
        <meta property="og:description" content="The official faucet from the Duino-Coin Team, designed to help new and experienced users explore the crypto ecosystem.">
        <meta property="og:title" content="DuinoFaucet">
        <meta property="og:site_name" content="DuinoFaucet">
        <meta property="og:url" content="https://faucet.duinocoin.com">


        <!-- Cookie banner -->
        <script type="text/javascript" id="cookieinfo" src="https://faucet.duinocoin.com/assets/js/cookies.min.js"></script>

        <!-- CSS -->
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bulma@0.9.3/css/bulma.min.css">
        <link rel="stylesheet" type="text/css" href="https://cdn.jsdelivr.net/npm/bulma-pageloader@0.3.0/dist/css/bulma-pageloader.min.css">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@creativebulma/bulma-divider@1.1.0/dist/bulma-divider.min.css">
        <link rel="preload" href="https://faucet.duinocoin.com/assets/css/style.css?v=3" as="style">
        <link rel="stylesheet" type="text/css" href="https://faucet.duinocoin.com/assets/css/style.css?v=3">

        <!-- JS -->
        <link rel="preload" href="https://faucet.duinocoin.com/assets/js/all.min.js" as="script">
        <script src="https://faucet.duinocoin.com/assets/js/all.min.js"></script>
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

        <br/><br/><br/>

        <div class="container section">
            <p class="title is-size-1" align="center">
                <img src="https://faucet.duinocoin.com/assets/images/duinofaucet-icon.png?v=2" class="image is-128x128" alt="DuinoFaucet Icon"> DuinoFaucet<br/>
                <label style="font-size: 32px;">The official Duino-Coin faucet made by the Duino-Coin team with support for Magi.</label>
            </p>

            <section>
                <div class="columns is-multiline">
                    <div class="column is-half">
                        <a href="https://faucet.duinocoin.com/duinocoin">
                            <div class="box">
                                <div class="columns is-vcentered">
                                    <div class="column is-narrow">
                                        <figure class="image is-32x32">
                                            <img class="is-rounded" src="https://faucet.duinocoin.com/assets/images/duinocoin.png" alt="Duino-Coin">
                                        </figure>
                                    </div>
                                    <div class="column">
                                        <span class="title is-size-5">
                                            Duino-Coin Faucet
                                        </span><br>
                                        <div class="subtitle is-size-6">
                                            <p style="">Claim 1 DUCO every 12 hours!</p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </a>
                    </div>
                    <div class="column is-half">
                        <a href="https://faucet.duinocoin.com/magi">
                            <div class="box">
                                <div class="columns is-vcentered">
                                    <div class="column is-narrow">
                                        <figure class="image is-32x32">
                                            <img class="is-rounded" src="https://faucet.duinocoin.com/assets/images/magi.png" alt="Magi (XMG)">
                                        </figure>
                                    </div>
                                    <div class="column">
                                        <span class="title is-size-5">
                                            Magi (XMG) Faucet
                                        </span><br>
                                        <div class="subtitle is-size-6">
                                            <p>Claim 0.1 XMG every 12 hours!</p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </a>
                    </div>
                </div>
            </section>


            <br/><br/>

            <style>

                @media (prefers-color-scheme: dark) {
                    #statlabel {
                        color: #b5b5b5!important;
                    }
                }
            </style>

            <section id="faucet_stats">
            <div class="container" data-aos="fade-right">
                <div class="divider" id="down"><p class="title is-size-3">DuinoFaucet Statistics</p></div>
                <div class="level is-multiline">
                    <div class="level-item has-text-centered">
                        <div class="box">
                            <p class="heading mb-0 is-size-6" id="statlabel">
                                <i class="fas fa-chart-pie"></i>
                                Total Claims
                            </p>
                            <p class="title"><?php echo number_format($total_payouts) ?></p>
                        </div>
                    </div>
                    <div class="level-item has-text-centered">
                        <div class="box">
                            <p class="heading mb-0 is-size-6" id="statlabel">
                                <i class="fas fa-calendar-day"></i>
                                Avg. Daily Claims
                            </p>
                            <p class="title"><?php echo round($daily, 0); ?></p>
                        </div>
                    </div>
                    <div class="level-item has-text-centered">
                        <div class="box">
                            <p class="heading mb-0 is-size-6" id="statlabel">
                                <i class="fas fa-clock"></i>
                                Days Online
                            </p>
                            <p class="title"><?php echo $days_since_start ?></p>
                        </div>
                    </div>
                </div>
                <div class="level is-multiline">
                    <div class="level-item has-text-centered">
                        <span class="heading is-size-6">As of <label class="counter" id="minutes_counter">00</label>:<label class="counter" id="seconds_counter">00</label> seconds ago</span>
                    </div>
                </div>


                <div class="columns is-centered">
                    <div class="column is-8">
                        <canvas id="stats_chart" class="chart-height is-full-mobile"></canvas>
                    </div>
                </div>

                <script>
                    var claimsData = <?php echo $claimsDataJSON; ?>;
                    var uniqueUsersData = <?php echo $uniqueUsersDataJSON; ?>;

                    var labels = Object.keys(claimsData);
                    var faucetclaims = Object.values(claimsData);
                    var uniqueusers = Object.values(uniqueUsersData);

                    var ctx = document.getElementById('stats_chart').getContext('2d');
                    var chart = new Chart(ctx, {
                        type: 'line',
                        data: {
                            labels: labels,
                            datasets: [{
                                label: 'Faucet Claims',
                                data: faucetclaims,
                                borderColor: 'rgba(50, 150, 250, 1)',
                                backgroundColor: 'rgba(75, 192, 192, 0.2)',
                                //borderColor: 'rgba(75, 192, 192, 1)',
                                borderWidth: 1,
                                pointRadius: 3,
                                fill: true
                            }, {
                                label: 'Unique Users',
                                data: uniqueusers,
                                borderColor: 'rgba(100, 200, 100, 1)',
                                backgroundColor: 'rgba(160, 220, 160, 0.2)',
                                //borderColor: 'rgba(54, 162, 235, 1)',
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
                                    text: 'DuinoFaucet 30-Day Claims Chart',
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
                                }
                            }
                        }

                    });
                </script>

            </div>

            </section>

            <br/><br/>

            <!-- Latest txns -->
            <section id="latest_txns">
                <div class="columns is-multiline">
                    <div class="column is-full">
                        <div class="box">
                            <div class="panel-body panel-pad">
                                <span class="title is-size-3">Recent transactions</span><br>
                                <span class="title is-size-5">Last 25 transactions combined from all faucets.</span><br>

                                <div class="panel-body">
                                    <div class="row">
                                        <div class="table-container" style="width: 100%;">
                                            <table class="table">
                                                <thead>
                                                <tr>
                                                    <th><label style="font-size: 18px;">Address</label></th>
                                                    <th><label style="font-size: 18px;">Amount</label></th>
                                                    <th><label style="font-size: 18px;">Date (UTC)</label></th>
                                                    <th><label style="font-size: 18px;">TX hash</label></th>
                                                </tr>
                                                </thead>
                                                <tbody>
                                                    <?php
                                                        if(is_array($fetchData)){
                                                            $id=1;
                                                            foreach($fetchData as $data){

                                                            if($data['currency'] == "DUCO") {
                                                                $explorer = "https://explorer.duinocoin.com/?search=";
								$payout_amount_display = $data["payout_amount"];
                                                            } elseif($data['currency'] == "XMG") {
                                                                $explorer = "https://magi.duinocoin.com/?search=";
								$payout_amount_display = $data["payout_amount"]-$magi_fee_amount;
                                                            }

                                                    ?>
                                                    <tr>
                                                        <td><?php echo htmlspecialchars(strlen($data['payout_address']) > 36 ? substr($data['payout_address'],0,36)."..." : $data['payout_address'], ENT_QUOTES, 'UTF-8'); ?></td>
                                                        <td><?php echo $payout_amount_display; ?> <?php echo $data['currency']??''; ?></td>
                                                        <td><?php echo date('m/d/Y, h:i:s A', strtotime($data['timestamp']??'')); ?></td>
                                                        <td><a href="<?php echo $explorer; ?><?php echo rawurlencode($data['transaction_id'] ?? ''); ?>" target="_blank" class="tx_link"><b><?php echo htmlspecialchars($data['transaction_id'] ?? '', ENT_QUOTES, 'UTF-8'); ?></b></a></td>
                                                    </tr>
                                                    <?php $id++;}}else{ ?>
                                                    <tr>
                                                        <td colspan="4">
                                                        <?php echo $fetchData; ?>
                                                    </td>
                                                    </tr>
                                                    <?php } ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

            </section>

        <br/><br/>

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
    var minutesLabel = document.getElementById("minutes_counter");
    var secondsLabel = document.getElementById("seconds_counter");
    var totalSeconds = 0;
    setInterval(setTime, 1000);

    function setTime() {
            ++totalSeconds;
            secondsLabel.innerHTML = pad(totalSeconds % 60);
            minutesLabel.innerHTML = pad(parseInt(totalSeconds / 60));
    }

    function pad(val) {
            var valString = val + "";
            if (valString.length < 2) {
            return "0" + valString;
            } else {
            return valString;
            }
    }
</script>
