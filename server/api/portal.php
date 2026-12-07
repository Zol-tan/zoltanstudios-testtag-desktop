<?php
// ============================================================
// Customer equipment register  ->  /api/portal.php?action=equipment
//
//   equipment   GET  cert, email   public
//
// Same proof as the certificate lookup (services.php?action=certificate):
// a certificate number AND the email on that job. With both, the customer
// sees every job for that email (or that portal account): each tagged item
// with its latest result, when it's next due, and its result history - what
// an auditor asks for. Readings, notes, internal ids and other customers'
// details are never returned. A mismatch gives the same message whichever
// half was wrong.
// ============================================================

declare(strict_types=1);
require_once __DIR__ . '/_lib.php';

header('Cache-Control: no-store');

const PORTAL_NOT_FOUND = 'We could not find a certificate matching that number and email. Please check both and try again.';

function portal_fail(): void
{
    usleep(250000);
    json_error(404, PORTAL_NOT_FOUND);
}

switch (action()) {

    case 'equipment': {
        throttle('portal_equipment', 30, 600);
        $cert = strtoupper(trim((string)field('cert', '')));
        $email = strtolower(trim((string)field('email', '')));
        if (!preg_match('/^ZS[0-9]{4,8}$/', $cert) || strpos($email, '@') === false) portal_fail();

        $pdo = db();
        $s = $pdo->prepare('SELECT id, client_id, client_email FROM tt_jobs WHERE cert_number = ?');
        $s->execute([$cert]);
        $j = $s->fetch();
        if (!$j) portal_fail();

        // The email must belong to this job (job email, or its portal account).
        $userEmail = '';
        if (!empty($j['client_id'])) {
            $u = $pdo->prepare('SELECT email FROM users WHERE id = ?');
            $u->execute([$j['client_id']]);
            $userEmail = strtolower(trim((string)($u->fetchColumn() ?: '')));
        }
        $jobEmail = strtolower(trim((string)$j['client_email']));
        $ok = ($jobEmail !== '' && hash_equals($jobEmail, $email)) || ($userEmail !== '' && hash_equals($userEmail, $email));
        if (!$ok) portal_fail();

        // Every job for this customer: same email, or the same portal account.
        if (!empty($j['client_id'])) {
            $q = $pdo->prepare('SELECT * FROM tt_jobs WHERE client_id = ? OR LOWER(client_email) = ? ORDER BY test_date DESC');
            $q->execute([$j['client_id'], $email]);
        } else {
            $q = $pdo->prepare('SELECT * FROM tt_jobs WHERE LOWER(client_email) = ? ORDER BY test_date DESC');
            $q->execute([$email]);
        }
        $jobs = $q->fetchAll();

        $itemsQ = $pdo->prepare('SELECT asset_id, qr_id, description, equipment_class, location, overall_result FROM tt_items WHERE job_id = ? ORDER BY sort_order');
        $sites = [];
        $certs = [];
        foreach ($jobs as $job) {
            $siteKey = strtolower(preg_replace('/\s+/', ' ', trim((string)$job['site_address'])));
            if (!isset($sites[$siteKey])) {
                $sites[$siteKey] = ['site' => (string)$job['site_address'], 'nextTestDate' => (string)$job['next_test_date'],
                                    'lastTestDate' => (string)$job['test_date'], 'items' => []];
            }
            $certs[] = ['certNumber' => (string)$job['cert_number'], 'testDate' => (string)$job['test_date'],
                        'site' => (string)$job['site_address'], 'nextTestDate' => (string)$job['next_test_date'],
                        'jobType' => (string)($job['job_type'] ?? 'test_tag')];
            $itemsQ->execute([$job['id']]);
            foreach ($itemsQ->fetchAll() as $it) {
                // Same physical item across visits: its tag number (the label on it),
                // else its QR id. Older jobs gave the same tag a new QR id each visit.
                $tag = trim((string)$it['asset_id']);
                $key = $tag !== '' ? 't:' . strtolower(preg_replace('/\s+/', '', $tag))
                     : (trim((string)$it['qr_id']) !== '' ? 'q:' . $it['qr_id'] : 'x:' . $job['id'] . ':' . $it['description']);
                $res = in_array($it['overall_result'], ['pass', 'fail'], true) ? $it['overall_result'] : 'pass';
                $hist = ['date' => (string)$job['test_date'], 'result' => $res, 'cert' => (string)$job['cert_number']];
                if (!isset($sites[$siteKey]['items'][$key])) {
                    // Jobs are newest first, so the first sighting is the latest.
                    $sites[$siteKey]['items'][$key] = [
                        'tag' => $tag, 'description' => (string)$it['description'], 'class' => (string)$it['equipment_class'],
                        'location' => (string)$it['location'], 'result' => $res, 'testDate' => (string)$job['test_date'],
                        'nextTestDate' => (string)$job['next_test_date'], 'history' => [$hist],
                    ];
                } else {
                    $sites[$siteKey]['items'][$key]['history'][] = $hist;
                }
                if ($res === 'fail') $sites[$siteKey]['items'][$key]['failCount'] = ($sites[$siteKey]['items'][$key]['failCount'] ?? 0) + 1;
            }
        }
        $out = [];
        $today = gmdate('Y-m-d', time() + 11 * 3600);   // Melbourne, near enough for a due flag
        $soon = gmdate('Y-m-d', time() + 11 * 3600 + 30 * 86400);
        $tot = ['sites' => 0, 'items' => 0, 'fail' => 0, 'replace' => 0, 'overdue' => 0, 'nextDue' => ''];
        foreach ($sites as $site) {
            $items = array_values($site['items']);
            usort($items, function ($a, $b) { return strnatcasecmp($a['tag'], $b['tag']); });
            foreach ($items as &$i) {
                $i['failCount'] = (int)($i['failCount'] ?? 0);
                // Failed on two or more visits: worth replacing rather than repairing again.
                $i['replace'] = $i['failCount'] >= 2;
            }
            unset($i);
            $site['items'] = $items;
            $n = (string)$site['nextTestDate'];
            $site['status'] = $n === '' ? 'unknown' : ($n < $today ? 'overdue' : ($n <= $soon ? 'due_soon' : 'ok'));
            $site['counts'] = ['total' => count($items),
                               'fail' => count(array_filter($items, function ($i) { return $i['result'] === 'fail'; })),
                               'replace' => count(array_filter($items, function ($i) { return $i['replace']; }))];
            $tot['sites']++; $tot['items'] += $site['counts']['total']; $tot['fail'] += $site['counts']['fail'];
            $tot['replace'] += $site['counts']['replace'];
            if ($site['status'] === 'overdue') $tot['overdue']++;
            if ($n !== '' && ($tot['nextDue'] === '' || $n < $tot['nextDue'])) $tot['nextDue'] = $n;
            $out[] = $site;
        }
        json_ok(['summary' => $tot, 'sites' => $out, 'certificates' => $certs]);
        break;
    }

    default:
        json_error(400, 'Unknown action.');
}
