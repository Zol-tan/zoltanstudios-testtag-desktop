#!/bin/bash
# Real API + the web app on php -S 127.0.0.1:8792 with SQLite; mail() goes to $W/mailbox.
# Then: python3 server/tests/reminders_test.py
set -e
R=$(cd "$(dirname "$0")/../.." && pwd); H=$R/business-suite/tests/sync-harness; W=/tmp/remt; PORT=8792
[ -f $W/php.pid ] && kill $(cat $W/php.pid) 2>/dev/null || true
pkill -f "php -[S] 127.0.0.1:8793" 2>/dev/null || true
rm -rf $W && mkdir -p $W/www $W/sessions
cp -r $R/server/api $W/www/api; cp $R/dist/* $W/www/; cp $R/site/*.html $W/www/ 2>/dev/null || true; rm -f $W/www/api/mcp.php
cat > $W/www/api/config.php <<CFG
<?php
define('DB_HOST','x'); define('DB_NAME','x'); define('DB_USER','x'); define('DB_PASS','x');
define('SITE_NAME','ZoltanStudios'); define('SITE_URL','http://127.0.0.1:$PORT');
define('ADMIN_EMAIL','admin@example.test');
define('ALLOWED_ORIGINS',[]); define('INVITE_ONLY',false);
define('SMTP_ENABLED',false); define('SMTP_HOST',''); define('SMTP_PORT',587); define('SMTP_USER','');
define('SMTP_PASS',''); define('SMTP_SECURE','tls'); define('SMTP_FROM','zoltan@example.test'); define('SMTP_FROM_NAME','ZoltanStudios');
define('UPLOAD_DIR', __DIR__.'/../uploads/'); define('MAX_UPLOAD_BYTES', 1000000);
define('CONFIGURED',true); define('DEBUG_MODE',true);
define('SESSION_PATH','$W/sessions');
CFG
php -r '
[$_, $f, $h, $db] = $argv; $s = file_get_contents($f);
$a = strpos($s, "    \$dsn = sprintf("); $b = strpos($s, "SET time_zone"); $b = strpos($s, "\n", $b);
$rep = "    require_once \"$h/sqlite_pdo.php\";\n    \$pdo = new SqliteStandIn(\"sqlite:$db\", null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);\n    \$pdo->exec(\"PRAGMA busy_timeout=5000\");";
file_put_contents($f, substr($s, 0, $a) . $rep . substr($s, $b));' $W/www/api/_lib.php $H $W/test.db
python3 $H/make_schema.py $R/server/api $W/schema.sql
php -r '
[$_, $db, $schema] = $argv;
$p = new PDO("sqlite:$db"); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$p->exec(file_get_contents($schema));
$now = gmdate("Y-m-d H:i:s");
$p->prepare("INSERT INTO users (id,email,password_hash,first_name,last_name,role,is_admin,created_at) VALUES (?,?,?,?,?,?,1,?)")
  ->execute(["adm00000000000000001","admin@example.test",password_hash("TestPassword123",PASSWORD_DEFAULT),"Test","Admin","admin",$now]);
$p->prepare("INSERT INTO users (id,email,password_hash,first_name,last_name,company,role,created_at) VALUES (?,?,?,?,?,?,?,?)")
  ->execute(["cli00000000000000001","sam@acmecafe.test",password_hash("x",PASSWORD_DEFAULT),"Sam","Lee","Acme Cafe","client",$now]);
$p->prepare("INSERT INTO api_tokens (id,label,token_hash,scope,created_at) VALUES (?,?,?,?,?)")
  ->execute(["tok1","test",hash("sha256","TESTAPITOKEN"),"testtag_push",$now]);
$tz = new DateTimeZone("Australia/Melbourne");
$d = function($n) use ($tz) { return (new DateTime("now",$tz))->modify(($n>=0?"+":"").$n." days")->format("Y-m-d"); };
$job = function($id,$cert,$cid,$name,$co,$email,$phone,$site,$test,$next,$type="test_tag") use ($p,$now) {
  $p->prepare("INSERT INTO tt_jobs (id,cert_number,client_id,client_name,client_company,client_email,client_phone,site_address,environment,retest_months,test_date,next_test_date,tester_name,tester_license,status,created_at,last_updated) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
    ->execute([$id,$cert,$cid,$name,$co,$email,$phone,$site,"office",12,$test,$next,"Ben","x","complete",$now,$now]);
  try { $p->prepare("UPDATE tt_jobs SET job_type=? WHERE id=?")->execute([$type,$id]); } catch (Exception $e) {}
};
try { $p->exec("ALTER TABLE tt_jobs ADD COLUMN job_type VARCHAR(30) NOT NULL DEFAULT \"test_tag\""); } catch (Exception $e) {}
$job("jA","ZS000101","cli00000000000000001","Sam Lee","Acme Cafe","","","1 Main St, Coburg",$d(-360),$d(5));
$job("jA0","ZS000050","cli00000000000000001","Sam Lee","Acme Cafe","sam@acmecafe.test","","1 Main St, Coburg",$d(-725),$d(-360));
$job("jC","ZS000102","","Bob Builder","Bob Builds","","0400 111 222","9 Site Rd, Preston",$d(-362),$d(3));
$job("jD","ZS000103","","Dana Dee","Dee Dental","dana@deedental.test","","5 Smile St",$d(-375),$d(-10));
$job("jE","ZS000104","","Eve Eng","","eve@example.test","","7 Far Rd",$d(-345),$d(20));
$job("jF","ZS000105","","Fay Far","","fay@example.test","","8 Later St",$d(-165),$d(200));
$job("jG","ZS000106","","Gus Gone","","gus@example.test","","2 Old St",$d(-565),$d(-200));
$job("jH","ZS000107","","Hal Gen","Hal Hire","hal@hire.test","","Depot",$d(-363),$d(2),"generator_inspection");
foreach (["Kettle","Toaster","Microwave"] as $i=>$x) $p->prepare("INSERT INTO tt_items (id,job_id,qr_id,description,equipment_class,overall_result,sort_order) VALUES (?,?,?,?,?,?,?)")->execute(["i$i","jA","Q$i",$x,"I","pass",$i]);
$p->exec("CREATE TABLE IF NOT EXISTS tt_reminder_optout (email VARCHAR(255) NOT NULL PRIMARY KEY, source VARCHAR(20) NOT NULL DEFAULT \"link\", created_at VARCHAR(40) NOT NULL DEFAULT \"\")");
$p->prepare("INSERT INTO tt_reminder_optout (email,source,created_at) VALUES (?,?,?)")->execute(["dana@deedental.test","link",$now]);
' $W/test.db $W/schema.sql
cat > $W/sendmail.sh <<SM
#!/bin/bash
{ echo "=====MAIL====="; cat; } >> $W/mailbox
SM
chmod +x $W/sendmail.sh; : > $W/mailbox
# Stand-in for OpenStreetMap's geocoder, on its own port (php -S is single-threaded).
mkdir -p $W/geo; cat > $W/geo/index.php <<'GEO'
<?php
$q = strtolower($_GET['q'] ?? '');
$at = ['coburg' => [-37.744, 144.966], 'brunswick' => [-37.767, 144.961], 'fawkner' => [-37.703, 144.960], 'geelong' => [-38.149, 144.361]];
file_put_contents(__DIR__ . '/hits.log', $q . "\n", FILE_APPEND);
header('Content-Type: application/json');
foreach ($at as $k => $v) if (strpos($q, $k) !== false) { echo json_encode([['lat' => (string)$v[0], 'lon' => (string)$v[1]]]); exit; }
echo '[]';
GEO
(cd $W/geo && setsid php -S 127.0.0.1:8793 -t $W/geo > $W/geo.log 2>&1 < /dev/null &)
(cd $W/www && ZS_GEOCODE_URL=http://127.0.0.1:8793/index.php setsid php -d sendmail_path=$W/sendmail.sh -S 127.0.0.1:$PORT -t $W/www > $W/server.log 2>&1 < /dev/null & echo $! > $W/php.pid)
sleep 1; echo "up on $PORT"
