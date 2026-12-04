<?php

/**
 * Standalone FQHC denial and adjustment viewer.
 *
 * @package OpenEMR
 */

declare(strict_types=1);

require_once("../globals.php");
// Older OpenEMR installations expose legacy ACL helpers from this file.
// Current installations load the ACL classes through globals.php; avoid a
// fatal error when the legacy compatibility file is not present.
if (is_file("$srcdir/acl.inc.php")) {
    require_once("$srcdir/acl.inc.php");
}

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;

if (!AclMain::aclCheckCore('acct', 'rep') && !AclMain::aclCheckCore('acct', 'rep_a')) {
    AccessDeniedHelper::denyWithTemplate(
        "ACL check failed for acct/rep or acct/rep_a: Denials Viewer",
        xl("Denials Viewer")
    );
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$selectedCode = trim((string)($_GET['denial_code'] ?? ''));
$csrfToken = (string)($_GET['csrf_token_form'] ?? '');
if ($selectedCode !== '' && !CsrfUtils::verifyCsrfToken($csrfToken, session: $session)) {
    CsrfUtils::csrfNotVerified();
}

$denialWhere = <<<'SQL'
    a.deleted IS NULL
    AND (
        NULLIF(TRIM(COALESCE(a.reason_code, '')), '') IS NOT NULL
        OR COALESCE(a.adj_amount, 0) <> 0
    )
    SQL;

$codeRows = sqlStatement(
    "SELECT DISTINCT TRIM(a.reason_code) AS reason_code
       FROM ar_activity AS a
      WHERE a.deleted IS NULL
        AND NULLIF(TRIM(COALESCE(a.reason_code, '')), '') IS NOT NULL
      ORDER BY reason_code"
);
$denialCodes = ['CO-18', 'CO-29'];
while ($codeRow = sqlFetchArray($codeRows)) {
    $code = trim((string)($codeRow['reason_code'] ?? ''));
    if ($code !== '' && !in_array($code, $denialCodes, true)) {
        $denialCodes[] = $code;
    }
}
sort($denialCodes, SORT_NATURAL | SORT_FLAG_CASE);

$where = $denialWhere;
$binds = [];
if ($selectedCode !== '') {
    if (strcasecmp($selectedCode, 'Adjustment') === 0) {
        $where .= " AND NULLIF(TRIM(COALESCE(a.reason_code, '')), '') IS NULL";
    } elseif (preg_match('/^CO-(\d+)$/i', $selectedCode, $matches)) {
        $where .= " AND (
            UPPER(TRIM(COALESCE(a.reason_code, ''))) = UPPER(?)
            OR TRIM(COALESCE(a.reason_code, '')) = ?
            OR UPPER(COALESCE(a.memo, '')) LIKE UPPER(?)
        )";
        $binds = [$selectedCode, $matches[1], '%' . $selectedCode . '%'];
    } else {
        $where .= " AND UPPER(TRIM(COALESCE(a.reason_code, ''))) = UPPER(?)";
        $binds[] = $selectedCode;
    }
}

$sql = <<<'SQL'
    SELECT
        a.pid, a.encounter,
        COALESCE(NULLIF(TRIM(a.reason_code), ''), 'Adjustment') AS denial_code,
        a.memo, a.adj_amount, a.pay_amount, a.post_time, a.post_date,
        a.code_type, a.code, a.modifier,
        p.fname, p.mname, p.lname,
        e.date AS dos,
        COALESCE(ic.name, NULLIF(TRIM(ins.plan_name), ''), 'Patient / Unknown Payer') AS payer_name,
        s.created_time AS session_post_time
    FROM ar_activity AS a
    LEFT JOIN patient_data AS p ON p.pid = a.pid
    LEFT JOIN form_encounter AS e ON e.pid = a.pid AND e.encounter = a.encounter
    LEFT JOIN ar_session AS s ON s.session_id = a.session_id
    LEFT JOIN insurance_companies AS ic ON ic.id = s.payer_id
    LEFT JOIN insurance_data AS ins ON ins.id = (
        SELECT ins2.id
          FROM insurance_data AS ins2
         WHERE ins2.pid = a.pid
           AND ins2.provider = CAST(s.payer_id AS CHAR)
           AND ins2.type = CASE a.payer_type
               WHEN 1 THEN 'primary' WHEN 2 THEN 'secondary' WHEN 3 THEN 'tertiary'
               ELSE ins2.type END
           AND (ins2.date <= DATE(COALESCE(e.date, a.post_time)) OR ins2.date IS NULL)
           AND (ins2.date_end >= DATE(COALESCE(e.date, a.post_time)) OR ins2.date_end IS NULL)
         ORDER BY ins2.date DESC, ins2.id DESC LIMIT 1
    )
    WHERE 
    SQL . $where . "\nORDER BY COALESCE(e.date, a.post_time) DESC, a.pid, a.encounter, a.sequence_no";

$rows = [];
$totalDenialAmount = 0.0;
$totalDenialCount = 0;
$adjustmentCount = 0;
$co18Count = 0;
$co29Count = 0;
$result = sqlStatement($sql, $binds);
while ($row = sqlFetchArray($result)) {
    $rows[] = $row;
    $denialCode = strtoupper(trim((string)($row['denial_code'] ?? '')));
    if ($denialCode === 'ADJUSTMENT' || $denialCode === '') {
        $adjustmentCount++;
        continue;
    }

    $totalDenialCount++;
    $totalDenialAmount += (float)($row['adj_amount'] ?? 0);
    if ($denialCode === 'CO-18' || $denialCode === '18') {
        $co18Count++;
    }
    if ($denialCode === 'CO-29' || $denialCode === '29') {
        $co29Count++;
    }
}

function fqhcDenialHint(string $code): string
{
    $code = strtoupper(trim($code));
    return match ($code) {
        'CO-18', '18' => 'Verify missing or invalid claim information; correct and resubmit or appeal with supporting documentation.',
        'CO-29', '29' => 'Check timely filing; appeal with proof of timely submission or verify payer receipt.',
        default => 'Review the ERA/EOB, payer policy, claim history, and supporting documentation.'
    };
}

function fqhcMoney(mixed $amount): string
{
    return number_format((float)$amount, 2, '.', ',');
}

function fqhcDate(mixed $value): string
{
    $value = trim((string)$value);
    return $value === '' ? '' : substr($value, 0, 10);
}

function fqhcTriageAction(string $code): string
{
    return match (strtoupper(trim($code))) {
        'CO-18', '18' => 'CO-18 matched: verify 276/277 status, compare the earlier claim, then follow the corrected-claim, write-off, or distinct-service branch below.',
        'CO-29', '29' => 'CO-29 matched: compare DOS with the payer limit, verify timely-filing evidence, then follow the appeal, exception, or write-off branch below.',
        default => 'Review the ERA/EOB and payer policy; route this adjustment to the appropriate billing work queue.'
    };
}

?>
<!DOCTYPE html>
<html>
<head>
    <title><?php echo xlt('Denials Viewer'); ?></title>
    <?php Header::setupHeader(); ?>
    <style>
        #report_parameters {
            margin: 0;
            padding: 0.75rem 1rem;
            border-bottom: 1px solid rgba(128, 128, 128, 0.35);
        }
        #report_results {
            margin: 0;
            padding: 0 1rem 1rem;
        }
        .fqhc-filter {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            margin: 0;
        }
        .fqhc-filter label {
            margin: 0;
            font-weight: 600;
            white-space: nowrap;
        }
        .fqhc-summary {
            margin: 1rem 0;
        }
        .fqhc-table {
            width: 100%;
            margin-bottom: 0;
        }
        .fqhc-table th {
            white-space: nowrap;
            font-weight: 700;
            border-top: 0;
            vertical-align: middle;
        }
        .fqhc-table td {
            vertical-align: top;
        }
        .fqhc-note {
            min-width: 18rem;
        }
        .fqhc-nav {
            margin: 0.75rem 0;
        }
        .fqhc-triage { margin-top: 1.25rem; }
        .fqhc-triage h2 { font-size: 1.15rem; margin-top: 0; }
        .fqhc-triage h3 { font-size: 1rem; margin-top: 1rem; }
        .fqhc-triage ol { margin-bottom: 0; padding-left: 1.35rem; }
        .fqhc-triage li { margin-bottom: 0.35rem; }
        #fqhc-loader {
            position: fixed;
            inset: 0;
            z-index: 2000;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(255, 255, 255, 0.82);
            transition: opacity 0.15s ease;
        }
        #fqhc-loader.fqhc-loader-hidden {
            opacity: 0;
            pointer-events: none;
        }
        .fqhc-loader-card {
            min-width: 14rem;
            padding: 1rem 1.25rem;
            text-align: center;
            border: 1px solid rgba(0, 0, 0, 0.12);
            border-radius: 0.25rem;
            background: #fff;
            box-shadow: 0 0.25rem 1rem rgba(0, 0, 0, 0.12);
        }
        .fqhc-loader-card .spinner-border {
            width: 2rem;
            height: 2rem;
        }
        @media (max-width: 575.98px) {
            #report_parameters,
            #report_results {
                padding-left: 0.75rem;
                padding-right: 0.75rem;
            }
            .fqhc-filter {
                align-items: flex-start;
                flex-wrap: wrap;
            }
        }
        @media print {
            #report_parameters, .fqhc-nav { display: none; }
            #report_results { margin-top: 0; }
        }
    </style>
    <script>
        function fqhcRestoreSession() {
            return typeof top.restoreSession === 'function' ? top.restoreSession() : true;
        }

        function fqhcPrint() {
            window.print();
            return false;
        }

        function fqhcShowLoader() {
            var loader = document.getElementById('fqhc-loader');
            if (loader) {
                loader.classList.remove('fqhc-loader-hidden');
                loader.setAttribute('aria-hidden', 'false');
            }
        }

        function fqhcHideLoader() {
            var loader = document.getElementById('fqhc-loader');
            if (loader) {
                loader.classList.add('fqhc-loader-hidden');
                loader.setAttribute('aria-hidden', 'true');
            }
        }

        document.addEventListener('DOMContentLoaded', function () {
            fqhcHideLoader();
        });

        window.addEventListener('pageshow', function () {
            fqhcHideLoader();
        });

        $(function () {
            fqhcHideLoader();
            $('form.fqhc-filter').on('submit', function () {
                fqhcShowLoader();
            });
            if (typeof oeFixedHeaderSetup === 'function') {
                oeFixedHeaderSetup(document.getElementById('fqhc_denials_table'));
            }
            var printWindow = top.printLogSetup ? top : (window.opener ? window.opener.top : null);
            if (printWindow && typeof printWindow.printLogSetup === 'function') {
                printWindow.printLogSetup(document.getElementById('printbutton'));
            }
        });
    </script>
</head>
<body class="body_top">
    <div id="fqhc-loader" role="status" aria-live="polite" aria-label="<?php echo attr(xlt('Loading denials')); ?>">
        <div class="fqhc-loader-card">
            <div class="spinner-border text-primary" aria-hidden="true"></div>
            <div class="mt-2"><?php echo xlt('Loading denials...'); ?></div>
        </div>
    </div>
    <!-- <span class="title"><?php echo xlt('Denials Viewer'); ?></span>
    <div class="fqhc-nav btn-group" role="group" aria-label="<?php echo attr(xlt('Report navigation')); ?>">
        <a class="btn btn-secondary" href="../main/tabs/main.php" onclick="return fqhcRestoreSession();"><?php echo xlt('Home'); ?></a>
        <a class="btn btn-secondary" href="../main/tabs/main.php" onclick="return fqhcRestoreSession();"><?php echo xlt('Reports'); ?></a>
        <a class="btn btn-secondary btn-print" id="printbutton" href="#" onclick="return fqhcPrint();"><?php echo xlt('Print'); ?></a>
    </div> -->

    <div id="report_parameters">
        <form method="get" action="fqhc_denials_viewer.php" class="fqhc-filter" onsubmit="fqhcShowLoader(); return fqhcRestoreSession()">
            <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>">
            <label for="denial_code"><?php echo xlt('Denial / Adjustment Code'); ?>:</label>
            <select id="denial_code" name="denial_code" class="form-control d-inline-block w-auto" onchange="fqhcShowLoader(); this.form.submit()">
                <option value=""<?php echo $selectedCode === '' ? ' selected' : ''; ?>><?php echo xlt('All Denials'); ?></option>
                <?php foreach ($denialCodes as $code) { ?>
                    <option value="<?php echo attr($code); ?>"<?php echo strcasecmp($selectedCode, $code) === 0 ? ' selected' : ''; ?>><?php echo text($code); ?></option>
                <?php } ?>
                <option value="Adjustment"<?php echo strcasecmp($selectedCode, 'Adjustment') === 0 ? ' selected' : ''; ?>><?php echo xlt('Adjustment without reason code'); ?></option>
            </select>
            <button type="submit" class="btn btn-primary"><?php echo xlt('Refresh'); ?></button>
        </form>
    </div>

    <div id="report_results">
    <div class="fqhc-summary alert alert-info">
        <?php echo text((string)$totalDenialCount); ?> <?php echo xlt('denials'); ?>
        &nbsp;|&nbsp; <?php echo xlt('Total denial adjustment amount'); ?>:
        $<?php echo text(fqhcMoney($totalDenialAmount)); ?>
        &nbsp;|&nbsp; <?php echo xlt('CO-18'); ?>: <?php echo text((string)$co18Count); ?>
        &nbsp;|&nbsp; <?php echo xlt('CO-29'); ?>: <?php echo text((string)$co29Count); ?>
        &nbsp;|&nbsp; <?php echo xlt('Uncoded adjustments'); ?>: <?php echo text((string)$adjustmentCount); ?>
        <?php if ($selectedCode !== '') { ?>
            &nbsp;|&nbsp; <?php echo xlt('Filter'); ?>: <?php echo text($selectedCode); ?>
        <?php } ?>
    </div>

    <div class="table-responsive">
        <table id="fqhc_denials_table" class="table table-striped table-sm fqhc-table">
            <thead><tr>
                <th><?php echo xlt('Patient Name / PID'); ?></th>
                <th><?php echo xlt('Encounter ID'); ?></th>
                <th><?php echo xlt('DOS'); ?></th>
                <th><?php echo xlt('Payer'); ?></th>
                <th><?php echo xlt('CPT/HCPCS'); ?></th>
                <th><?php echo xlt('Denial / Adjustment Reason'); ?></th>
                <th class="text-right"><?php echo xlt('Adjustment'); ?></th>
                <th class="text-right"><?php echo xlt('Paid'); ?></th>
                <th><?php echo xlt('Session / Post Date'); ?></th>
                <th class="fqhc-note"><?php echo xlt('Resolution Hint'); ?></th>
            </tr></thead>
            <tbody>
            <?php if (empty($rows)) { ?>
                <tr><td colspan="10" class="text-center"><?php echo xlt('No denial or adjustment records found.'); ?></td></tr>
            <?php } else { foreach ($rows as $row) {
                $patientName = trim(implode(' ', array_filter([$row['lname'] ?? '', $row['fname'] ?? '', $row['mname'] ?? ''])));
                $procedureCode = trim((string)($row['code'] ?? ''));
                $modifier = trim((string)($row['modifier'] ?? ''));
                if ($modifier !== '') {
                    $procedureCode .= '-' . $modifier;
                }
                $denialCode = (string)($row['denial_code'] ?? 'Adjustment');
                ?>
                <tr>
                    <td><?php echo text($patientName !== '' ? $patientName : 'Unknown'); ?><br><small><?php echo text((string)($row['pid'] ?? '')); ?></small></td>
                    <td><?php echo text((string)($row['encounter'] ?? '')); ?></td>
                    <td><?php echo text(fqhcDate($row['dos'] ?? '')); ?></td>
                    <td><?php echo text((string)($row['payer_name'] ?? 'Patient / Unknown Payer')); ?></td>
                    <td><?php echo text($procedureCode !== '' ? $procedureCode : 'Claim-level'); ?></td>
                    <td><?php echo text($denialCode); ?><br><small><?php echo text((string)($row['memo'] ?? '')); ?></small></td>
                    <td class="text-right">$<?php echo text(fqhcMoney($row['adj_amount'] ?? 0)); ?></td>
                    <td class="text-right">$<?php echo text(fqhcMoney($row['pay_amount'] ?? 0)); ?></td>
                    <td><?php echo text(fqhcDate($row['post_date'] ?? ($row['session_post_time'] ?? $row['post_time'] ?? ''))); ?></td>
                    <td class="fqhc-note">
                        <?php echo text(fqhcDenialHint($denialCode)); ?><br>
                        <small><?php echo text(fqhcTriageAction($denialCode)); ?></small>
                    </td>
                </tr>
            <?php } } ?>
            </tbody>
        </table>
    </div>
    <section class="fqhc-triage card" aria-labelledby="fqhc-triage-heading">
        <div class="card-body">
            <h2 id="fqhc-triage-heading"><?php echo xlt('CO-18 / CO-29 Start → Check → Triage'); ?></h2>
            <div class="row">
                <div class="col-lg-6">
                    <h3><?php echo xlt('CO-18 — Exact duplicate claim/service'); ?></h3>
                    <ol>
                        <li><strong><?php echo xlt('Start:'); ?></strong> <?php echo xlt('Check the payer portal and 276/277 status.'); ?></li>
                        <li><strong><?php echo xlt('Check 1:'); ?></strong> <?php echo xlt('Is an earlier claim for the same patient, DOS, payer, and CPT/HCPCS paid or pending?'); ?>
                            <ul><li><strong><?php echo xlt('Yes → Check 2:'); ?></strong> <?php echo xlt('Was this intended to fix an error on the original claim?'); ?>
                                <ul><li><strong><?php echo xlt('Yes:'); ?></strong> <?php echo xlt('Resubmit as corrected claim, Frequency Code 7, with original ICN/CCN in Loop 2300 REF*F8.'); ?></li>
                                <li><strong><?php echo xlt('No:'); ?></strong> <?php echo xlt('Post CO-18 contractual write-off and close the duplicate line.'); ?></li></ul>
                            </li><li><strong><?php echo xlt('No → Check 3:'); ?></strong> <?php echo xlt('Were two distinct same-day services/encounters performed?'); ?>
                                <ul><li><strong><?php echo xlt('Yes:'); ?></strong> <?php echo xlt('Apply modifier 25, 59, XE, XP, 76, or 77 with notes and resubmit.'); ?></li>
                                <li><strong><?php echo xlt('No:'); ?></strong> <?php echo xlt('Check batch/status sync and remove the erroneous duplicate.'); ?></li></ul>
                            </li></ul>
                        </li>
                    </ol>
                </div>
                <div class="col-lg-6">
                    <h3><?php echo xlt('CO-29 — Timely filing limit expired'); ?></h3>
                    <ol>
                        <li><strong><?php echo xlt('Start:'); ?></strong> <?php echo xlt('Compare DOS against the payer timely filing limit.'); ?></li>
                        <li><strong><?php echo xlt('Check 1:'); ?></strong> <?php echo xlt('Is there 277CA, 999, or portal proof of timely initial filing?'); ?>
                            <ul><li><strong><?php echo xlt('Yes:'); ?></strong> <?php echo xlt('File a timely-filing appeal with proof.'); ?></li>
                            <li><strong><?php echo xlt('No → Check 2:'); ?></strong> <?php echo xlt('Is this a secondary claim delayed by a primary EOB/835 or retroactive Medicaid/Medicare eligibility?'); ?>
                                <ul><li><strong><?php echo xlt('Yes:'); ?></strong> <?php echo xlt('Appeal with the primary EOB or retroactive approval notice.'); ?></li>
                                <li><strong><?php echo xlt('No → Check 3:'); ?></strong> <?php echo xlt('Is there a valid payer filing exception or unworked front-end rejection proof?'); ?>
                                    <ul><li><strong><?php echo xlt('Yes:'); ?></strong> <?php echo xlt('Escalate to the billing lead or payer representative.'); ?></li>
                                    <li><strong><?php echo xlt('No:'); ?></strong> <?php echo xlt('Post CO-29 contractual write-off, log root cause, and never balance-bill the patient.'); ?></li></ul>
                                </li></ul>
                            </li></ul>
                        </li>
                    </ol>
                </div>
            </div>
        </div>
    </section>
    </div>
</body>
</html>
