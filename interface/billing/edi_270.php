<?php

/**
 * main file for the 270 batch creation.
 * This report is the batch report required for batch eligibility verification.
 *
 * This program creates the batch for the x12 270 eligibility file
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Terry Hill <terry@lilysystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2010 MMF Systems, Inc
 * @copyright Copyright (c) 2016 Terry Hill <terry@lillysystems.com>
 * @copyright Copyright (c) 2017 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019-2020 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2019-2020 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\Billing\EDI270;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

$srcDir = OEGlobalsBag::getInstance()->getSrcDir();
require_once($srcDir . '/options.inc.php');
require_once($srcDir . '/appointments.inc.php');

$session = SessionWrapperFactory::getInstance()->getActiveSession();

if (!empty($_POST)) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
}

// Element data separator
$eleDataSep = "*";
// Segment Terminator
$segTer = "~";
// Component Element separator
$compEleSep     = ":";

// filter conditions for the report and batch creation

$from_date      = (isset($_POST['form_from_date'])) ? DateToYYYYMMDD($_POST['form_from_date']) : date('Y-m-d');
$to_date        = (isset($_POST['form_to_date'])) ? DateToYYYYMMDD($_POST['form_to_date']) : date('Y-m-d');
$form_facility  = (!empty($_POST['form_facility'])) ? $_POST['form_facility'] : '';
$form_provider  = (!empty($_POST['form_users'])) ? $_POST['form_users'] : '';
$exclusionScope = hash('sha256', serialize([$from_date, $to_date, $form_facility, $form_provider]));
$excludeEventIds = [];
$postedExclusionScope = $_POST['exclusion_scope'] ?? '';
$removedRows = $_POST['removedrows'] ?? '';
if (
    is_string($postedExclusionScope) &&
    hash_equals($exclusionScope, $postedExclusionScope) &&
    is_string($removedRows) &&
    $removedRows !== ''
) {
    foreach (explode(',', $removedRows) as $eventId) {
        if (ctype_digit($eventId) && (int) $eventId > 0) {
            $excludeEventIds[] = (int) $eventId;
        }
    }
    $excludeEventIds = array_values(array_unique($excludeEventIds));
}
$x12_partner    = (!empty($_POST['form_x12'])) ? $_POST['form_x12'] : '';
$X12info        = EDI270::getX12Partner($x12_partner);

// grab appointments, sort by date and make unique to first upcoming appt by pid.
$appts = fetchAppointments($from_date, $to_date);
$appts = sortAppointments($appts);
$appts = unique_by_key($appts, 'pid');
$ids = [];
foreach ($appts as $eid) {
    $ids[] = $eid['pc_eid'];
}
//Set up the sql variable binding array (this prevents sql-injection attacks)
$sqlBindArray = [];

$ids = count($ids) > 0 ? implode(',', $ids) : "'0'";
$where  = "e.pc_eid in($ids) ";

if ($form_facility != "") {
    $where .= " AND f.id = ? ";
    array_push($sqlBindArray, $form_facility);
}

if ($form_provider != "") {
    $where .= " AND d.id = ? ";
    array_push($sqlBindArray, $form_provider);
}

if ($excludeEventIds) {
    $excludePlaceholders = implode(',', array_fill(0, count($excludeEventIds), '?'));
    $where .= " AND e.pc_eid NOT IN ($excludePlaceholders)";
    $sqlBindArray = array_merge($sqlBindArray, $excludeEventIds);
}
    $where .= " AND (i.policy_number is NOT NULL AND i.policy_number != '')";
    $where .= " GROUP BY p.pid ORDER BY c.name";
    $query = sprintf("SELECT e.pc_facility,
        e.pc_eid,
        p.lname,
        p.fname,
        p.mname,
        DATE_FORMAT(p.dob, '%%Y%%m%%d') as dob,
        p.ss,
        p.sex,
        p.pid,
        p.pubpid,
        i.subscriber_ss,
        i.policy_number,
        i.provider as payer_id,
        i.subscriber_relationship,
        i.subscriber_lname,
        i.subscriber_fname,
        i.subscriber_mname,
        DATE_FORMAT(i.subscriber_dob, '%%Y%%m%%d') as subscriber_dob,
        i.policy_number,
        i.subscriber_sex,
        DATE_FORMAT(i.date,'%%Y%%m%%d') as date,
        d.id as providerID,
        d.lname as provider_lname,
        d.fname as provider_fname,
        d.npi as provider_npi,
        d.upin as provider_pin,
        f.federal_ein as federal_ein,
        f.facility_npi as facility_npi,
        f.name as facility_name,
        c.cms_id as cms_id,
        c.eligibility_id as eligibility_id,
        c.name as payer_name
        FROM openemr_postcalendar_events AS e
        LEFT JOIN users AS d on (e.pc_aid is not null and e.pc_aid = d.id)
        LEFT JOIN facility AS f on (f.id = e.pc_facility)
        LEFT JOIN patient_data AS p ON p.pid = e.pc_pid
        LEFT JOIN insurance_data AS i ON (i.id =(SELECT id FROM insurance_data AS i WHERE pid = p.pid AND type = 'primary' ORDER BY date DESC LIMIT 1))
        LEFT JOIN insurance_companies as c ON (c.id = i.provider)
        WHERE %s ", $where);

    // Run the query
    $rslt = sqlStatement($query, $sqlBindArray);
    $res = [];
    while ($row = sqlFetchArray($rslt)) {
        foreach ($appts as $tmp) {
            if ((int)$tmp['pc_eid'] === (int)$row['pc_eid']) {
                $row['pc_eventDate'] = date("Ymd", strtotime((string) $tmp['pc_eventDate']));
            }
        }
        $res[] = $row;
    }
    // Get the facilities information
    $facilities     = getUserFacilities($session->get('authUserID'));

    // Get the Providers information
    $providers      = EDI270::getUsernames();

    //Get the x12 partners information
    $clearinghouses = EDI270::getX12Partner();

    if (isset($_POST['form_xmit']) && !empty($_POST['form_xmit']) && $res) {
        $eFlag = !OEGlobalsBag::getInstance()->getBoolean('disable_eligibility_log');
        // make the batch request
        $log = EDI270::requestRealTimeEligible($res, $X12info, $segTer, $compEleSep, $eFlag);
        $e = strpos((string) $log, "Error:");
        if ($e !== false) {
            $errorMessage = xlt("One or more transactions failed") . "\n" . $log . "\n";
            if ($eFlag) {
                $log = $errorMessage;
            } else {
                $alertmsg = $errorMessage;
            }
        }
        if ($eFlag) {
            $partnerName = is_array($X12info) ? (string) ($X12info['name'] ?? 'x12-partner') : 'x12-partner';
            $partnerSlug = preg_replace('/[^a-z0-9_-]/', '', strtolower($partnerName)) ?: 'x12-partner';
            $fn = sprintf(
                'elig-log_%s_%s.txt',
                $partnerSlug,
                date("Y-m-d_H-i-s")
            );
            $log = str_replace('~', "~\r", $log);
            while (ob_get_level() > 0) {
                if (!ob_end_clean()) {
                    break;
                }
            }
            header('Content-Type: text/plain; charset=UTF-8');
            header("Content-Length: " . strlen($log));
            header('Content-Disposition: attachment; filename="' . $fn . '"');
            ob_start();
            echo $log;
            exit();
        }
    }

    if (isset($_POST['form_savefile']) && !empty($_POST['form_savefile']) && $res) {
        $validationErrors = EDI270::validate270Rows($res, $X12info);
        if ($validationErrors) {
            while (ob_get_level() > 0) {
                if (!ob_end_clean()) {
                    break;
                }
            }
            http_response_code(422);
            header('Content-Type: text/plain; charset=UTF-8');
            echo implode("\n", $validationErrors);
            exit;
        } else {
            $partnerName = (string) ($X12info['name'] ?? 'x12-partner');
            $partnerSlug = preg_replace('/[^a-z0-9_-]/', '', strtolower($partnerName)) ?: 'x12-partner';
            while (ob_get_level() > 0) {
                if (!ob_end_clean()) {
                    break;
                }
            }
            header('Content-Type: text/plain; charset=UTF-8');
            header(sprintf(
                'Content-Disposition: attachment; filename="batch-elig-270.%s.%s.txt"',
                $partnerSlug,
                date("Y-m-d_H-i-s")
            ));
            EDI270::printElig($res, $X12info, $segTer, $compEleSep);
            exit;
        }
    }

// unique multidimensional array by key
    function unique_by_key($source, $key): array
    {
        $i = 0;
        $rtn_array = [];
        $key_array = [];

        foreach ($source as $val) {
            if (!in_array($val[$key], $key_array)) {
                $key_array[$i] = $val[$key];
                $rtn_array[$i] = $val;
            }
            $i++;
        }
        return $rtn_array;
    }
    ?>

<html>

    <head>

        <title><?php echo xlt('Eligibility 270 Inquiry Batch'); ?></title>

        <?php Header::setupHeader('datetime-picker'); ?>

        <style>

            /* specifically include & exclude from printing */
            @media print {
                #report_parameters {
                    visibility: hidden;
                    display: none;
                }
                #report_parameters_daterange {
                    visibility: visible;
                    display: inline;
                }
                #report_results table {
                   margin-top: 0px;
                }
            }

            /* specifically exclude some from the screen */
            @media screen {
                #report_parameters_daterange {
                    visibility: hidden;
                    display: none;
                }
            }

            .edi270-loading-overlay {
                position: fixed;
                inset: 0;
                z-index: 2000;
                display: flex;
                align-items: center;
                justify-content: center;
                background: rgba(255, 255, 255, .82);
                cursor: progress;
            }
            .edi270-loading-overlay[hidden] {
                display: none;
            }
            .edi270-loading-panel {
                display: flex;
                align-items: center;
                gap: 12px;
                padding: 20px 28px;
                border: 1px solid var(--gray-300, #dee2e6);
                border-radius: 12px;
                background: var(--white, #fff);
                box-shadow: 0 8px 32px rgba(0, 0, 0, .1);
            }
            .edi270-loading-spinner {
                width: 24px;
                height: 24px;
                border: 3px solid var(--gray-300, #dee2e6);
                border-top-color: var(--primary, #007bff);
                border-radius: 50%;
                animation: edi270-loading-spin .8s linear infinite;
            }
            @keyframes edi270-loading-spin {
                to { transform: rotate(360deg); }
            }
            @media (prefers-reduced-motion: reduce) {
                .edi270-loading-spinner {
                    animation: none;
                }
            }

        </style>

        <script>

            var stringBatch  = <?php echo xlj('Please select X12 partner, required to create the 270 batch'); ?>;
            var stringNoRows = <?php echo xlj('There are no eligibility rows to process.'); ?>;
            var stringRefreshing = <?php echo xlj('Refreshing eligibility results. Please wait...'); ?>;
            var stringBatchProcessing = <?php echo xlj('Generating the 270 batch. Please wait...'); ?>;
            var stringEligibilityProcessing = <?php echo xlj('Requesting eligibility. Please wait...'); ?>;
            var stringDownloadStarted = <?php echo xlj('The file is ready. Check your browser downloads.'); ?>;
            var stringRequestFailed = <?php echo xlj('The request failed. Check the Network response and OpenEMR logs.'); ?>;
            var stringNetworkFailed = <?php echo xlj('The request could not reach the server. Check your connection and OpenEMR logs.'); ?>;
            var stringResponseFailed = <?php echo xlj('The server returned an unexpected response. Check the Network response and OpenEMR logs.'); ?>;
            var edi270SubmissionPending = false;
            var eligibilityLogEnabled = <?php echo OEGlobalsBag::getInstance()->getBoolean('disable_eligibility_log') ? 'false' : 'true'; ?>;

            function finishBatchSubmission() {
                edi270SubmissionPending = false;
                var form = document.getElementById('theform');
                var loader = document.getElementById('edi270-loading');
                if (form) {
                    form.removeAttribute('aria-busy');
                }
                document.getElementById('form_xmit').value = '';
                document.getElementById('form_savefile').value = '';
                if (loader) {
                    loader.hidden = true;
                }
            }

            function showSubmissionMessage(message, isError) {
                var messageElement = document.getElementById('edi270-submission-message');
                if (!messageElement) {
                    return;
                }
                messageElement.className = isError ? 'alert alert-danger' : 'alert alert-success';
                messageElement.textContent = message;
                messageElement.hidden = false;
            }

            function showSubmissionLoader(message) {
                var form = document.getElementById('theform');
                var loader = document.getElementById('edi270-loading');
                form.setAttribute('aria-busy', 'true');
                document.getElementById('edi270-loading-message').textContent = message;
                loader.hidden = false;
                document.getElementById('edi270-submission-message').hidden = true;
            }

            function downloadBatchResponse(xhr) {
                var disposition = xhr.getResponseHeader('Content-Disposition') || '';
                var filenameMatch = disposition.match(/filename="?([^";]+)"?/i);
                var filename = filenameMatch ? filenameMatch[1].trim() : 'eligibility-270.txt';
                filename = filename.replace(/[\\/:*?"<>|\u0000-\u001F]/g, '_');

                var objectUrl = URL.createObjectURL(xhr.response);
                var link = document.createElement('a');
                link.href = objectUrl;
                link.download = filename;
                link.style.display = 'none';
                document.body.appendChild(link);
                link.click();
                link.remove();
                window.setTimeout(function () {
                    URL.revokeObjectURL(objectUrl);
                }, 60000);

                finishBatchSubmission();
                showSubmissionMessage(stringDownloadStarted, false);
            }

            function submitReportForm() {
                if (edi270SubmissionPending) {
                    return false;
                }
                edi270SubmissionPending = true;
                validate_policy();
                showSubmissionLoader(stringRefreshing);
                window.requestAnimationFrame(function () {
                    document.getElementById('theform').requestSubmit();
                });
                return false;
            }

            function resetExcludedRows() {
                if (edi270SubmissionPending) {
                    return false;
                }
                document.getElementById('removedrows').value = '';
                return submitReportForm();
            }

            function submitBatchRequest(isEligibilityRequest) {
                var form = document.getElementById('theform');

                if (edi270SubmissionPending) {
                    return false;
                }

                document.getElementById('form_xmit').value = isEligibilityRequest ? 'true' : '';
                document.getElementById('form_savefile').value = isEligibilityRequest ? '' : 'true';
                edi270SubmissionPending = true;
                showSubmissionLoader(isEligibilityRequest ? stringEligibilityProcessing : stringBatchProcessing);

                if (isEligibilityRequest && !eligibilityLogEnabled) {
                    window.requestAnimationFrame(function () {
                        form.requestSubmit();
                    });
                    return false;
                }

                var xhr = new XMLHttpRequest();
                xhr.open('POST', form.action, true);
                xhr.responseType = 'blob';
                xhr.onload = function () {
                    if (xhr.status < 200 || xhr.status >= 300) {
                        finishBatchSubmission();
                        var failureMessage = stringRequestFailed + ' (HTTP ' + xhr.status + ').';
                        var contentType = xhr.getResponseHeader('Content-Type') || '';
                        if (/text\/plain/i.test(contentType)) {
                            var reader = new FileReader();
                            reader.onload = function () {
                                var responseText = String(reader.result || '').trim();
                                showSubmissionMessage(responseText || failureMessage, true);
                            };
                            reader.onerror = function () {
                                showSubmissionMessage(failureMessage, true);
                            };
                            reader.readAsText(xhr.response);
                        } else {
                            showSubmissionMessage(failureMessage, true);
                        }
                        return;
                    }

                    var disposition = xhr.getResponseHeader('Content-Disposition') || '';
                    if (/attachment/i.test(disposition)) {
                        downloadBatchResponse(xhr);
                        return;
                    }

                    var contentType = xhr.getResponseHeader('Content-Type') || '';
                    if (/text\/html/i.test(contentType)) {
                        finishBatchSubmission();
                        showSubmissionMessage(stringResponseFailed, true);
                        return;
                    }

                    finishBatchSubmission();
                    showSubmissionMessage(stringResponseFailed, true);
                };
                xhr.onerror = function () {
                    finishBatchSubmission();
                    showSubmissionMessage(stringNetworkFailed, true);
                };
                xhr.onabort = function () {
                    finishBatchSubmission();
                };
                xhr.send(new FormData(form));
                return false;
            }

            // Dismiss a row from this report without changing its source records.
            function deletetherow(id) {
                var row = document.getElementById('PR' + id);
                if (!row) {
                    return;
                }
                row.hidden = true;
                var removedRows = document.getElementById('removedrows');
                var excludedIds = removedRows.value ? removedRows.value.split(',') : [];
                if (excludedIds.indexOf(String(id)) === -1) {
                    excludedIds.push(String(id));
                }
                removedRows.value = excludedIds.join(',');
                document.getElementById('reset-excluded-rows').hidden = false;
            }

            //  To validate the batch file generation - for the required field [clearing house/x12 partner]
            function validate_batch(eFlag) {
                if (!document.querySelector('#report_results tbody tr[id^="PR"]:not([hidden])')) {
                    showSubmissionMessage(stringNoRows, true);
                    return false;
                }
                if (document.getElementById('form_x12').value == '') {
                    showSubmissionMessage(stringBatch, true);
                    return false;
                }
                return submitBatchRequest(eFlag === true);
            }

            // Clear action fields while retaining dismissed rows for the next request.

            function validate_policy()
            {
                document.getElementById('form_savefile').value = "";
                document.getElementById('form_xmit').value = "";
                return true;
            }

            // To toggle the clearing house empty validation message
            function toggleMessage(id,x12){

                var spanstyle = String();

                spanstyle       = document.getElementById(id).style.visibility;
                selectoption    = document.getElementById(x12).value;

                if(selectoption != '')
                {
                    document.getElementById(id).style.visibility = "hidden";
                }
                else
                {
                    document.getElementById(id).style.visibility = "visible";
                    document.getElementById(id).style.display = "inline";
                }
                return true;

            }

            $(function () {
                $('.datepicker').datetimepicker({
                    <?php $datetimepicker_timepicker = false; ?>
                    <?php $datetimepicker_showseconds = false; ?>
                    <?php $datetimepicker_formatInput = true; ?>
                    <?php require(OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'); ?>
                    <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
                });
            });

        </script>

    </head>
    <body class="body_top">

        <!-- Required for the popup date selectors -->
        <div id="overDiv" style="position:absolute; visibility:hidden; z-index:1000;"></div>
        <div id="edi270-loading" class="edi270-loading-overlay" role="status" aria-live="polite" hidden>
            <div class="edi270-loading-panel">
                <span class="edi270-loading-spinner" aria-hidden="true"></span>
                <span id="edi270-loading-message"></span>
            </div>
        </div>

        <span class='title'><?php echo xlt('Report'); ?> - <?php echo xlt('Eligibility 270 Inquiry Batch'); ?></span>
        <div id="edi270-submission-message" class="alert" role="alert" hidden></div>

        <div id="report_parameters_daterange">
            <?php echo text(oeFormatShortDate($from_date)) . " &nbsp; " . xlt('to{{Range}}') . "&nbsp; " . text(oeFormatShortDate($to_date)); ?>
        </div>

        <form method='post' name='theform' id='theform' action='edi_270.php' onsubmit="return top.restoreSession()">
            <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
            <input type="hidden" name="removedrows" id="removedrows" value="<?php echo attr(implode(',', $excludeEventIds)); ?>">
            <input type="hidden" name="exclusion_scope" value="<?php echo attr($exclusionScope); ?>">
            <div id="report_parameters">
                <table>
                    <tr>
                        <td width='550px'>
                            <div style='float:left'>
                                <table class='text'>
                                    <tr>
                                        <td class='col-form-label'>
                                            <?php echo xlt('From'); ?>:
                                        </td>
                                        <td>
                                           <input type='text' class='datepicker form-control' name='form_from_date' id="form_from_date" size='10' value='<?php echo attr(oeFormatShortDate($from_date)); ?>'>
                                        </td>
                                        <td class='col-form-label'>
                                            <?php echo xlt('To{{Range}}'); ?>:
                                        </td>
                                        <td>
                                           <input type='text' class='datepicker form-control' name='form_to_date' id="form_to_date" size='10' value='<?php echo attr(oeFormatShortDate($to_date)); ?>'>
                                        </td>
                                        <td>&nbsp;</td>
                                    </tr>

                                    <tr>
                                        <td class='col-form-label'>
                                            <?php echo xlt('Facility'); ?>:
                                        </td>
                                        <td>
                                            <?php dropdown_facility($form_facility, 'form_facility', false);  ?>
                                        </td>
                                        <td class='col-form-label'>
                                            <?php echo xlt('Provider'); ?>:
                                        </td>
                                        <td>
                                            <select name='form_users' class='form-control' onchange='return submitReportForm();'>
                                                <option value=''>-- <?php echo xlt('All'); ?> --</option>
                                                <?php foreach ($providers as $user) : ?>
                                                    <option value='<?php echo attr($user['id']); ?>'
                                                        <?php echo $form_provider == $user['id'] ? " selected " : null; ?>
                                                    ><?php echo text($user['fname'] . " " . $user['lname']); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td>&nbsp;
                                        </td>
                                    </tr>

                                    <tr>
                                        <td class='col-form-label'>
                                            <?php echo xlt('X12 Partner'); ?>:
                                        </td>
                                        <td colspan='5'>
                                            <select name='form_x12' id='form_x12' class='form-control' onchange='return toggleMessage("emptyVald","form_x12");'>
                                                <option value=''>--<?php echo xlt('select'); ?>--</option>
                                                <?php
                                                if (isset($clearinghouses) && !empty($clearinghouses)) {
                                                    foreach ($clearinghouses as $clearinghouse) {
                                                        if (!empty($clearinghouse['id'])) {
                                                            echo "<option value='" . attr($clearinghouse['id']) . "'" .
                                                                (!empty($X12info['id']) && ($clearinghouse['id'] == $X12info['id']) ? " selected " : '') . ">" . text($clearinghouse['name']) . "</option>";
                                                        }
                                                    }
                                                }
                                                ?>
                                            </select>
                                                <span id='emptyVald' class='text-danger' style='font-size:12px;visibility: <?php echo (!empty($X12info['id'])) ? "hidden" : ""; ?>'> *
                                                    <?php echo xlt('Clearing house info required for EDI 270 batch creation.'); ?></span>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </td>
                        <td align='left' valign='middle' height="100%">
                            <table style='border-left:1px solid; width:100%; height:100%' >
                                <tr>
                                    <td>
                                        <div class="text-center">
                                            <div class="btn-group" role="group">
                                                <button type="button" class='btn btn-secondary btn-refresh' onclick='return submitReportForm();'>
                                                    <?php echo xlt('Refresh'); ?>
                                                </button>
                                                <button type="button" id="reset-excluded-rows" class='btn btn-secondary'
                                                    onclick='return resetExcludedRows();' <?php echo $excludeEventIds ? '' : 'hidden'; ?>>
                                                    <?php echo xlt('Reset Excluded'); ?>
                                                </button>
                                                <button type="button" class='btn btn-secondary btn-transmit' onclick='return validate_batch(false);'>
                                                    <?php echo xlt('Create batch'); ?>
                                                </button>
                                                <?php if (OEGlobalsBag::getInstance()->getBoolean('enable_eligibility_requests')) : ?>
                                                    <button type="button" class='btn btn-secondary btn-transmit' onclick='return validate_batch(true);'>
                                                        <?php echo xlt('Request Eligibility'); ?>
                                                    </button>
                                                <?php endif; ?>
                                                <input type='hidden' name='form_savefile' id='form_savefile' value=''>
                                                <input type='hidden' name='form_xmit' id='form_xmit' value=''>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>
            </div>
            <div class='text'>
                <?php echo xlt('Please choose date range criteria above, and click Refresh to view results.'); ?>
            </div>

        </form>

        <?php
        if ($res) {
            EDI270::showElig($res, $X12info, $segTer, $compEleSep);
        }
        ?>
    </body>

    <script>
        <?php
        if (!empty($alertmsg)) {
            echo " showSubmissionMessage(" . js_escape($alertmsg) . ", true);\n";
        } ?>
    </script>

</html>
