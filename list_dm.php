<?php
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

session_start();
require_once 'config.php';
require_once 'main.php';
require_once 'email_template.php';
require_once 'dm_period.php';
require_once __DIR__ . '/org_mapping.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

if (!isset($conn) && isset($pdo)) {
    $conn = $pdo;
} elseif (!isset($pdo) && isset($conn)) {
    $pdo = $conn;
}
org_set_pdo($conn);   // President / BU Admin mapping (Email Mapping > Companies / Groups & Departments)

// COMPANY: the Account Mapping is the master. The company written on the debit memo is only used when the account has none there.
$coJoin = ''; $coExpr = 'dm.company';
try {
    if ($conn->query("SHOW COLUMNS FROM account_emails LIKE 'company'")->fetch()) {
        $coJoin = " LEFT JOIN (SELECT TRIM(account_number) AS acc, MAX(NULLIF(TRIM(company), '')) AS company FROM account_emails GROUP BY TRIM(account_number)) aec ON aec.acc = TRIM(dm.account_number) ";
        $coExpr = "COALESCE(aec.company, NULLIF(TRIM(dm.company), ''), '')";
    }
} catch (Throwable $e) {}

if (!function_exists('dm_recipients')) {
    // TO / CC from the Account Mapping.
    //   active + email   -> employee            | active, no email -> BU Admin (department > group > company), else President
    //   resigned         -> BU Admin, else President (President in CC)
    // President(s) come from the Companies tab, BU Admin(s) from the Groups & Departments tab. The old per-account
    // columns are only used while nothing is mapped. TO holds ONE address; every other recipient goes to CC.
    function dm_recipients($row) {
        $out = ['to' => '', 'cc' => ''];
        if (!$row) return $out;
        $employee  = trim((string)($row['email_address'] ?? ''));
        $org       = org_lookup($row);
        $legacy_a  = trim((string)($row['bu_admin_coordinator_email'] ?? ($row['bu_admin_email'] ?? '')));
        $legacy_p  = trim((string)($row['president_email'] ?? ''));
        $bu_admins  = !empty($org['bu_admins'])  ? $org['bu_admins']  : ($legacy_a !== '' ? [$legacy_a] : []);
        $presidents = !empty($org['presidents']) ? $org['presidents'] : ($legacy_p !== '' ? [$legacy_p] : []);
        $others    = preg_split('/[;,\s]+/', (string)($row['other_cc'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $resigned  = strtolower(trim((string)($row['employee_status'] ?? 'active'))) === 'resigned';

        if ($resigned) {
            $to_list = !empty($bu_admins) ? $bu_admins : $presidents;
            $cc      = array_merge($presidents, $others);
        } else {
            $to_list = ($employee !== '') ? [$employee] : (!empty($bu_admins) ? $bu_admins : $presidents);
            $cc      = $others;
        }
        $to = '';
        $extra = [];
        foreach ($to_list as $e) {
            $e = trim((string)$e);
            if ($e === '') continue;
            if ($to === '' && filter_var($e, FILTER_VALIDATE_EMAIL)) { $to = $e; } else { $extra[] = $e; }
        }
        if ($to === '' && !empty($to_list)) { $to = trim((string)$to_list[0]); $extra = array_slice($to_list, 1); }   // keep it visible so it can be corrected
        $seen = [strtolower($to) => true];
        $cc_clean = [];
        foreach (array_merge($extra, $cc) as $e) {
            $e = trim((string)$e);
            if ($e === '' || isset($seen[strtolower($e)]) || !filter_var($e, FILTER_VALIDATE_EMAIL)) continue;
            $seen[strtolower($e)] = true;
            $cc_clean[] = $e;
        }
        $out['to'] = $to;
        $out['cc'] = implode(', ', $cc_clean);
        return $out;
    }
}

// -------------------------------------------------------------------------
// INTEGRATED AJAX HANDLERS (DATI NAKALAGAY SA EMAIL_HUB.PHP)
// -------------------------------------------------------------------------
if (isset($_GET['action'])) {
    while (ob_get_level()) {
        ob_end_clean();
    }
    
    header('Content-Type: application/json; charset=utf-8');
    $action = $_GET['action'];

    // Always answer with JSON: no stray warnings, no timeout for big selections, fatal errors reported as JSON
    ini_set('display_errors', '0');
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');
    ob_start();

    function dm_json_out($payload) {
        while (ob_get_level()) { ob_end_clean(); }
        $flags = (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0) | JSON_PARTIAL_OUTPUT_ON_ERROR;
        echo json_encode($payload, $flags);
    }

    register_shutdown_function(function () {
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            while (ob_get_level()) { ob_end_clean(); }
            if (!headers_sent()) { header('Content-Type: application/json; charset=utf-8'); }
            echo json_encode(['status' => 'error', 'message' => 'Server error: ' . $err['message']]);
        }
    });

    function getDefaultEmailContent($account_number, $company, $recipient_name = '', $employee_id = '', $mobile_number = '', $data_coverage = 'As of current billing', $approved_plan_display = '0.00', $current_charges_display = '0.00', $final_dm_val = '0.00') {
        if (function_exists('getEmailTemplate')) {
            $template = getEmailTemplate($account_number, $company, $recipient_name, $employee_id, $mobile_number, $data_coverage, $approved_plan_display, $current_charges_display, $final_dm_val);
            return [
                'subject' => $template['subject'],
                'body'    => $template['body']
            ];
        }
        throw new Exception("Critical Error: email_template.php or getEmailTemplate() function is missing.");
    }

    function checkSharedDriveSOA($conn, $account_number, $dm_id, $start_date, $end_date, $item_ids = []) {
        if (empty($dm_id) || $dm_id == 0) return false;
        
        $soa_query = "SELECT COUNT(*) as cnt 
                      FROM debit_memo_items dmi 
                      JOIN pdf_extracted_details pdf ON pdf.account_number = ? 
                      WHERE dmi.dm_id = ?";
        $soa_params = [$account_number, $dm_id];
        
        if (!empty($item_ids) && is_array($item_ids)) {
            $placeholders = implode(',', array_fill(0, count($item_ids), '?'));
            $soa_query .= " AND dmi.id IN ($placeholders)";
            foreach ($item_ids as $iid) {
                $soa_params[] = (int)$iid;
            }
        } elseif (!empty($start_date) && !empty($end_date)) {
            $soa_query .= " AND dmi.coverage_start >= ? AND dmi.coverage_end <= ?";
            array_push($soa_params, $start_date, $end_date);
        }

        $soa_query .= " AND ABS(DATEDIFF(dmi.coverage_end, STR_TO_DATE(SUBSTRING_INDEX(pdf.billing_period, ' - ', -1), '%Y-%m-%d'))) <= 5
                        AND (
                            pdf.mobile_number IS NULL 
                            OR pdf.mobile_number = '' 
                            OR pdf.mobile_number = 'N/A' 
                            OR RIGHT(REGEXP_REPLACE(pdf.mobile_number, '[^0-9]', ''), 10) = RIGHT(REGEXP_REPLACE(dmi.mobile_number, '[^0-9]', ''), 10)
                        )";

        $stmt = $conn->prepare($soa_query);
        $stmt->execute($soa_params);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        
        return ($res && $res['cnt'] > 0);
    }

    function checkDataCoverageExists($conn, $dm_id, $start_date, $end_date) {
        if (empty($dm_id) || $dm_id == 0) return false;
        
        $query = "SELECT COUNT(*) as cnt FROM debit_memo_items WHERE dm_id = ?";
        $params = [$dm_id];
        
        if (!empty($start_date) && !empty($end_date)) {
            $query .= " AND coverage_start >= ? AND coverage_end <= ?";
            array_push($params, $start_date, $end_date);
        }
        
        $stmt = $conn->prepare($query);
        $stmt->execute($params);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        
        return ($res && $res['cnt'] > 0);
    }

    function calculateAccountSummaryMetrics($conn, $dm_id, $start_date = '', $end_date = '') {
        $itemQuery = "SELECT * FROM debit_memo_items WHERE dm_id = ?";
        $itemParams = [$dm_id];

        if (!empty($start_date) && !empty($end_date)) {
            $itemQuery .= " AND coverage_start >= ? AND coverage_end <= ?";
            $itemParams[] = $start_date;
            $itemParams[] = $end_date;
        }
        $itemQuery .= " ORDER BY coverage_start ASC";

        $stmtItems = $conn->prepare($itemQuery);
        $stmtItems->execute($itemParams);
        $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

        $total_final_dm = 0.00;
        $total_current_charges = 0.00;
        $total_approved_plan = 0.00;
        $raw_start_dates = [];
        $raw_end_dates = [];

        foreach ($items as $it) {
            $curr_charge_v = isset($it['current_charges']) ? (float)$it['current_charges'] : 0.00;
            $total_current_charges += $curr_charge_v;

            // 2025 & backward: Final DM | 2026 & forward: Final Excess Charges (see dm_period.php)
            $final_dm_val = dm_final_amount($it);
            $total_final_dm += $final_dm_val;

            if (isset($it['approved_plan'])) {
                $total_approved_plan += (float)$it['approved_plan'];
            }

            $c_start = $it['coverage_start'] ?? '';
            $c_end = $it['coverage_end'] ?? '';

            if (!empty($c_start) && !empty($c_end)) {
                $raw_start_dates[] = $c_start;
                $raw_end_dates[] = $c_end;
            }
        }

        if (!empty($raw_start_dates) && !empty($raw_end_dates)) {
            $data_coverage = date('M d, Y', strtotime(min($raw_start_dates))) . " to " . date('M d, Y', strtotime(max($raw_end_dates)));
        } else {
            $data_coverage = "As of current billing";
        }

        $approved_plan_display = ($total_approved_plan > 0) ? "₱ " . number_format($total_approved_plan, 2, '.', ',') : "₱ 0.00";
        $current_charges_display = "₱ " . number_format($total_current_charges, 2, '.', ',');
        $total_final_dm_display = number_format($total_final_dm, 2, '.', ',');

        return [
            'data_coverage' => $data_coverage,
            'approved_plan_display' => $approved_plan_display,
            'current_charges_display' => $current_charges_display,
            'total_final_dm' => $total_final_dm_display
        ];
    }

    // 1. GET BY PASTE
    if ($action === 'get_dm_ids_by_paste_advanced' || $action === 'get_dm_ids_by_paste') {
        $input = json_decode(file_get_contents('php://input'), true);
        $raw_text = $input['pasted_text'] ?? '';
        $global_start = $input['start_date'] ?? '';
        $global_end = $input['end_date'] ?? '';

        $resolved_accounts = [];
        
        if (!empty($raw_text)) {
            $lines = preg_split('/\r\n|\r|\n/', $raw_text);
            foreach ($lines as $line) {
                $line = trim($line);
                if (empty($line)) continue;
                
                $line = preg_replace('/\s+/', ' ', $line);
                $parts = explode(' ', $line);
                $account_number = $parts[0] ?? '';
                
                if (!empty($account_number)) {
                    $sql = "SELECT dm.dm_id, dm.account_number, dm.company, 
                            MIN(dmi.coverage_start) as min_start, MAX(dmi.coverage_end) as max_end 
                            FROM debit_memos dm 
                            LEFT JOIN debit_memo_items dmi ON dm.dm_id = dmi.dm_id
                            LEFT JOIN account_emails ae ON dm.account_number = ae.account_number 
                            WHERE (dm.account_number = ? OR ae.email_address = ? OR dm.dm_id = ?)
                            GROUP BY dm.dm_id, dm.account_number, dm.company";
                    
                    $stmt = $conn->prepare($sql);
                    $stmt->execute([$account_number, $account_number, $account_number]);
                    $memos = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    
                    if (!empty($memos)) {
                        foreach ($memos as $memo) {
                            $email_stmt = $conn->prepare("SELECT * FROM account_emails WHERE account_number = ?");
                            $email_stmt->execute([$memo['account_number']]);
                            $account_email_row = $email_stmt->fetch(PDO::FETCH_ASSOC);

                            $rcp             = dm_recipients($account_email_row);
                            $recipient_email = $rcp['to'];
                            $recipient_name  = ($account_email_row && !empty($account_email_row['full_name'])) ? $account_email_row['full_name'] : '';
                            $employee_id     = ($account_email_row && !empty($account_email_row['employee_id'])) ? $account_email_row['employee_id'] : '';
                            $mobile_number   = ($account_email_row && !empty($account_email_row['mobile_number'])) ? $account_email_row['mobile_number'] : '';

                            $final_start = !empty($global_start) ? $global_start : ($memo['min_start'] ?? '');
                            $final_end = !empty($global_end) ? $global_end : ($memo['max_end'] ?? '');

                            $metrics = calculateAccountSummaryMetrics($conn, $memo['dm_id'], $final_start, $final_end);
                            $defaults = getDefaultEmailContent($memo['account_number'], $memo['company'], $recipient_name, $employee_id, $mobile_number, $metrics['data_coverage'], $metrics['approved_plan_display'], $metrics['current_charges_display'], $metrics['total_final_dm']);
                            
                            $has_soa = checkSharedDriveSOA($conn, $memo['account_number'], $memo['dm_id'], $final_start, $final_end);
                            $has_data = checkDataCoverageExists($conn, $memo['dm_id'], $final_start, $final_end);

                            $resolved_accounts[] = [
                                'dm_id' => $memo['dm_id'] ?? 0,
                                'account_number' => $memo['account_number'] ?? $account_number,
                                'company' => $memo['company'] ?? 'Walang Rekord',
                                'recipient_email' => $recipient_email,
                                'cc_emails' => $rcp['cc'],
                                'subject' => $defaults['subject'],
                                'html_content' => $defaults['body'],
                                'start_date' => $final_start,
                                'end_date' => $final_end,
                                'has_soa' => $has_soa,
                                'has_data' => $has_data,
                                'has_dm' => true,
                                'excess' => (float)str_replace(',', '', $metrics['total_final_dm'])
                            ];
                        }
                    } else {
                        $defaults = getDefaultEmailContent($account_number, 'Not Found in Database', '', '', '', 'As of current billing', '0.00', '₱ 0.00', '0.00');
                        $resolved_accounts[] = [
                            'dm_id' => 0,
                            'account_number' => $account_number,
                            'company' => 'Not Found in Database',
                            'recipient_email' => '',
                            'cc_emails' => '',
                            'subject' => $defaults['subject'],
                            'html_content' => $defaults['body'],
                            'start_date' => $global_start,
                            'end_date' => $global_end,
                            'has_soa' => false,
                            'has_data' => false,
                            'has_dm' => false
                        ];
                    }
                }
            }
        }
        
        dm_json_out(['status' => 'success', 'accounts' => $resolved_accounts]);
        exit;
    }

    // 2. GET BY CSV
    if ($action === 'get_dm_ids_by_csv') {
        $resolved_accounts = [];
        if (isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK) {
            $file_tmp_path = $_FILES['csv_file']['tmp_name'];
            $file_handle = fopen($file_tmp_path, 'r');
            
            if ($file_handle !== FALSE) {
                $header = fgetcsv($file_handle);
                while (($row = fgetcsv($file_handle)) !== FALSE) {
                    $account_number = trim($row[0] ?? '');
                    if (empty($account_number)) continue;
                    
                    $csv_start      = trim($row[1] ?? '');
                    $csv_end        = trim($row[2] ?? '');
                    $custom_to      = trim($row[3] ?? '');
                    $custom_cc      = trim($row[4] ?? '');
                    $custom_subject = trim($row[5] ?? '');
                    $custom_body    = trim($row[6] ?? '');
                    
                    $final_start = '';
                    $final_end = '';
                    if (!empty($csv_start)) {
                        $parsed = strtotime(str_replace('-', '/', $csv_start));
                        $final_start = $parsed !== false ? date('Y-m-d', $parsed) : $csv_start;
                    }
                    if (!empty($csv_end)) {
                        $parsed = strtotime(str_replace('-', '/', $csv_end));
                        $final_end = $parsed !== false ? date('Y-m-d', $parsed) : $csv_end;
                    }
                    
                    $sql = "SELECT dm.dm_id, dm.account_number, dm.company, 
                            MIN(dmi.coverage_start) as min_start, MAX(dmi.coverage_end) as max_end 
                            FROM debit_memos dm 
                            LEFT JOIN debit_memo_items dmi ON dm.dm_id = dmi.dm_id
                            LEFT JOIN account_emails ae ON dm.account_number = ae.account_number 
                            WHERE (dm.account_number = ? OR ae.email_address = ? OR dm.dm_id = ?)
                            GROUP BY dm.dm_id, dm.account_number, dm.company";
                    
                    $stmt = $conn->prepare($sql);
                    $stmt->execute([$account_number, $account_number, $account_number]);
                    $memos = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    
                    if (!empty($memos)) {
                        foreach ($memos as $memo) {
                            $email_stmt = $conn->prepare("SELECT * FROM account_emails WHERE account_number = ?");
                            $email_stmt->execute([$memo['account_number']]);
                            $account_email_row = $email_stmt->fetch(PDO::FETCH_ASSOC);

                            $rcp           = dm_recipients($account_email_row);
                            $db_email      = $rcp['to'];
                            $recipient_name = ($account_email_row && !empty($account_email_row['full_name'])) ? $account_email_row['full_name'] : '';
                            $employee_id    = ($account_email_row && !empty($account_email_row['employee_id'])) ? $account_email_row['employee_id'] : '';
                            $mobile_number  = ($account_email_row && !empty($account_email_row['mobile_number'])) ? $account_email_row['mobile_number'] : '';
                            
                            $recipient_email = !empty($custom_to) ? $custom_to : $db_email;
                            $cc_emails       = !empty($custom_cc) ? $custom_cc : $rcp['cc'];
                            
                            $resolved_start  = !empty($final_start) ? $final_start : ($memo['min_start'] ?? '');
                            $resolved_end    = !empty($final_end) ? $final_end : ($memo['max_end'] ?? '');

                            $metrics = calculateAccountSummaryMetrics($conn, $memo['dm_id'], $resolved_start, $resolved_end);
                            $defaults = getDefaultEmailContent($memo['account_number'], $memo['company'], $recipient_name, $employee_id, $mobile_number, $metrics['data_coverage'], $metrics['approved_plan_display'], $metrics['current_charges_display'], $metrics['total_final_dm']);
                            
                            $has_soa = checkSharedDriveSOA($conn, $memo['account_number'], $memo['dm_id'], $resolved_start, $resolved_end);
                            $has_data = checkDataCoverageExists($conn, $memo['dm_id'], $resolved_start, $resolved_end);

                            $resolved_accounts[] = [
                                'dm_id' => $memo['dm_id'] ?? 0,
                                'account_number' => $memo['account_number'] ?? $account_number,
                                'company' => $memo['company'] ?? 'Walang Rekord',
                                'recipient_email' => $recipient_email,
                                'cc_emails' => $cc_emails,
                                'subject' => !empty($custom_subject) ? $custom_subject : $defaults['subject'],
                                'html_content' => !empty($custom_body) ? $custom_body : $defaults['body'],
                                'start_date' => $resolved_start,
                                'end_date' => $resolved_end,
                                'has_soa' => $has_soa,
                                'has_data' => $has_data,
                                'has_dm' => true,
                                'excess' => (float)str_replace(',', '', $metrics['total_final_dm'])
                            ];
                        }
                    } else {
                        $defaults = getDefaultEmailContent($account_number, 'Not Found in Database', '', '', '', 'As of current billing', '0.00', '₱ 0.00', '0.00');
                        $resolved_accounts[] = [
                            'dm_id' => 0,
                            'account_number' => $account_number,
                            'company' => 'Not Found in Database',
                            'recipient_email' => $custom_to,
                            'cc_emails' => $custom_cc,
                            'subject' => !empty($custom_subject) ? $custom_subject : $defaults['subject'],
                            'html_content' => !empty($custom_body) ? $custom_body : $defaults['body'],
                            'start_date' => $final_start,
                            'end_date' => $final_end,
                            'has_soa' => false,
                            'has_data' => false,
                            'has_dm' => false
                        ];
                    }
                }
                fclose($file_handle);
            }
        }
        
        dm_json_out(['status' => 'success', 'accounts' => $resolved_accounts]);
        exit;
    }

    // 2b. LIGHT REVIEW LIST (checked dm_ids + coverage dates only - no email text built here)
    if ($action === 'get_bulk_review_light') {
        $input = json_decode(file_get_contents('php://input'), true);
        $ids = [];
        foreach ((isset($input['dm_ids']) && is_array($input['dm_ids'])) ? $input['dm_ids'] : [] as $v) {
            $v = (int)$v;
            if ($v > 0) $ids[$v] = $v;
        }
        $ids = array_values($ids);
        $gs = trim((string)($input['start_date'] ?? ''));
        $ge = trim((string)($input['end_date'] ?? ''));

        if (empty($ids)) {
            dm_json_out(['status' => 'success', 'accounts' => []]);
            exit;
        }

        $in = implode(',', array_fill(0, count($ids), '?'));
        $range = '';
        $range_params = [];
        if ($gs !== '' && $ge !== '') {
            $range = " AND dmi.coverage_start >= ? AND dmi.coverage_end <= ?";
            $range_params = [$gs, $ge];
        }

        // memos + coverage + number of items in range (one query for all accounts)
        $stmt = $conn->prepare("SELECT dm.dm_id, dm.account_number, dm.company,
                                       MIN(dmi.coverage_start) AS min_start, MAX(dmi.coverage_end) AS max_end, COUNT(dmi.id) AS item_cnt
                                FROM debit_memos dm
                                LEFT JOIN debit_memo_items dmi ON dmi.dm_id = dm.dm_id" . $range . "
                                WHERE dm.dm_id IN ($in)
                                GROUP BY dm.dm_id, dm.account_number, dm.company");
        $stmt->execute(array_merge($range_params, $ids));
        $memos = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $m) { $memos[(int)$m['dm_id']] = $m; }

        // which of them have an SOA (one query for all accounts)
        $soa_ids = [];
        try {
            $stmt = $conn->prepare("SELECT DISTINCT dm.dm_id
                                    FROM debit_memos dm
                                    JOIN debit_memo_items dmi ON dmi.dm_id = dm.dm_id
                                    JOIN pdf_extracted_details pdf ON pdf.account_number = dm.account_number
                                    WHERE dm.dm_id IN ($in)" . $range . "
                                      AND ABS(DATEDIFF(dmi.coverage_end, STR_TO_DATE(SUBSTRING_INDEX(pdf.billing_period, ' - ', -1), '%Y-%m-%d'))) <= 5
                                      AND (
                                          pdf.mobile_number IS NULL OR pdf.mobile_number = '' OR pdf.mobile_number = 'N/A'
                                          OR RIGHT(REGEXP_REPLACE(pdf.mobile_number, '[^0-9]', ''), 10) = RIGHT(REGEXP_REPLACE(dmi.mobile_number, '[^0-9]', ''), 10)
                                      )");
            $stmt->execute(array_merge($ids, $range_params));
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $d) { $soa_ids[(int)$d] = true; }
        } catch (Throwable $e) {
            error_log('get_bulk_review_light SOA check: ' . $e->getMessage());
        }

        // recipients from the account mapping (one query for all accounts)
        $acc_nums = [];
        foreach ($memos as $m) { $acc_nums[trim((string)$m['account_number'])] = true; }
        $mapping = [];
        if (!empty($acc_nums)) {
            $nums = array_keys($acc_nums);
            $in2 = implode(',', array_fill(0, count($nums), '?'));
            $stmt = $conn->prepare("SELECT * FROM account_emails WHERE account_number IN ($in2)");
            $stmt->execute($nums);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) { $mapping[trim((string)$r['account_number'])] = $r; }
        }

        // excess charges per account for the same coverage range (2025 & backward: Final DM | 2026 & forward: Final Excess Charges)
        $excess = [];
        try {
            $stmt = $conn->prepare("SELECT dmi.* FROM debit_memo_items dmi WHERE dmi.dm_id IN ($in)" . $range);
            $stmt->execute(array_merge($ids, $range_params));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
                $k = (int)$it['dm_id'];
                $excess[$k] = (isset($excess[$k]) ? $excess[$k] : 0.0) + dm_final_amount($it);
            }
        } catch (Throwable $e) {
            error_log('get_bulk_review_light excess: ' . $e->getMessage());
        }

        $accounts = [];
        foreach ($ids as $id) {
            if (!isset($memos[$id])) continue;
            $m = $memos[$id];
            $rcp = dm_recipients(isset($mapping[trim((string)$m['account_number'])]) ? $mapping[trim((string)$m['account_number'])] : null);
            $accounts[] = [
                'dm_id'           => $id,
                'account_number'  => $m['account_number'],
                'company'         => $m['company'],
                'recipient_email' => $rcp['to'],
                'cc_emails'       => $rcp['cc'],
                'subject'         => '',
                'html_content'    => '',
                'start_date'      => $gs !== '' ? $gs : ($m['min_start'] ?? ''),
                'end_date'        => $ge !== '' ? $ge : ($m['max_end'] ?? ''),
                'has_soa'         => isset($soa_ids[$id]),
                'has_data'        => ((int)$m['item_cnt'] > 0),
                'has_dm'          => true,
                'excess'          => round(isset($excess[$id]) ? $excess[$id] : 0.0, 2),
            ];
        }
        dm_json_out(['status' => 'success', 'accounts' => $accounts]);
        exit;
    }

    // 2c. EMAIL TEXT for a few accounts at a time (called while sending, batch by batch)
    if ($action === 'get_bulk_email_content') {
        $input = json_decode(file_get_contents('php://input'), true);
        $items = (isset($input['items']) && is_array($input['items'])) ? $input['items'] : [];
        $out = [];
        foreach ($items as $it) {
            $dm_id = (int)($it['dm_id'] ?? 0);
            $st = trim((string)($it['start_date'] ?? ''));
            $en = trim((string)($it['end_date'] ?? ''));
            $row = ['dm_id' => $dm_id, 'subject' => '', 'html_content' => ''];
            if ($dm_id > 0) {
                $stmt = $conn->prepare("SELECT account_number, company FROM debit_memos WHERE dm_id = ?");
                $stmt->execute([$dm_id]);
                $memo = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($memo) {
                    $stmt = $conn->prepare("SELECT * FROM account_emails WHERE account_number = ?");
                    $stmt->execute([$memo['account_number']]);
                    $ae = $stmt->fetch(PDO::FETCH_ASSOC);
                    $recipient_name = ($ae && !empty($ae['full_name'])) ? $ae['full_name'] : '';
                    $employee_id    = ($ae && !empty($ae['employee_id'])) ? $ae['employee_id'] : '';
                    $mobile_number  = ($ae && !empty($ae['mobile_number'])) ? $ae['mobile_number'] : '';

                    $metrics  = calculateAccountSummaryMetrics($conn, $dm_id, $st, $en);
                    $defaults = getDefaultEmailContent($memo['account_number'], $memo['company'], $recipient_name, $employee_id, $mobile_number, $metrics['data_coverage'], $metrics['approved_plan_display'], $metrics['current_charges_display'], $metrics['total_final_dm']);
                    $row['subject']      = $defaults['subject'];
                    $row['html_content'] = $defaults['body'];
                }
            }
            $out[] = $row;
        }
        dm_json_out(['status' => 'success', 'items' => $out]);
        exit;
    }

    // 3. BULK EMAIL PREVIEW
    if ($action === 'get_bulk_email_preview') {
        $input = json_decode(file_get_contents('php://input'), true);
        $accounts_input = isset($input['accounts']) ? $input['accounts'] : [];
        dm_json_out(['status' => 'success', 'accounts' => $accounts_input]);
        exit;
    }

   // 4. SINGLE EMAIL PREVIEW (UPDATED WITH SOA ATTACHMENT FETCHING)
    if ($action === 'get_email_preview') {
        $dm_id = isset($_GET['dm_id']) ? intval($_GET['dm_id']) : 0;
        $item_ids_str = isset($_GET['item_ids']) ? trim($_GET['item_ids']) : '';
        $breakdown_item_ids = !empty($item_ids_str) ? array_filter(explode(',', $item_ids_str)) : [];

        $start_date = isset($_GET['start_date']) ? trim($_GET['start_date']) : '';
        $end_date   = isset($_GET['end_date']) ? trim($_GET['end_date']) : '';

        $stmt = $conn->prepare("SELECT * FROM debit_memos WHERE dm_id = ?");
        $stmt->execute([$dm_id]);
        $dm = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$dm) {
            dm_json_out(['status' => 'error', 'message' => 'Debit memo not found.']);
            exit;
        }

        $account_number = $dm['account_number'];
        $email_stmt = $conn->prepare("SELECT * FROM account_emails WHERE account_number = ?");
        $email_stmt->execute([$account_number]);
        $account_email_row = $email_stmt->fetch(PDO::FETCH_ASSOC);

        $rcp             = dm_recipients($account_email_row);
        $recipient_email = $rcp['to'];
        $recipient_name  = ($account_email_row && !empty($account_email_row['full_name'])) ? $account_email_row['full_name'] : '';
        $employee_id     = ($account_email_row && !empty($account_email_row['employee_id'])) ? $account_email_row['employee_id'] : '';
        $mobile_number   = ($account_email_row && !empty($account_email_row['mobile_number'])) ? $account_email_row['mobile_number'] : '';

        if (!empty($breakdown_item_ids)) {
            $in_clause = implode(',', array_map('intval', $breakdown_item_ids));
            $itemQuery = "SELECT * FROM debit_memo_items WHERE id IN ($in_clause) ORDER BY coverage_start ASC";
            $stmtItems = $conn->prepare($itemQuery);
            $stmtItems->execute();
        } else {
            $itemQuery = "SELECT * FROM debit_memo_items WHERE dm_id = ?";
            $itemParams = [$dm_id];
            if (!empty($start_date) && !empty($end_date)) {
                $itemQuery .= " AND coverage_start >= ? AND coverage_end <= ?";
                $itemParams[] = $start_date;
                $itemParams[] = $end_date;
            }
            $itemQuery .= " ORDER BY coverage_start ASC";
            $stmtItems = $conn->prepare($itemQuery);
            $stmtItems->execute($itemParams);
        }
        
        $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

        $total_final_dm = 0.00;
        $total_current_charges = 0.00;
        $total_approved_plan = 0.00;
        $raw_start_dates = [];
        $raw_end_dates = [];

        foreach ($items as $it) {
            $curr_charge_v = isset($it['current_charges']) ? (float)$it['current_charges'] : 0.00;
            $total_current_charges += $curr_charge_v;

            // 2025 & backward: Final DM | 2026 & forward: Final Excess Charges (see dm_period.php)
            $final_dm_val = dm_final_amount($it);
            $total_final_dm += $final_dm_val;

            if (isset($it['approved_plan'])) {
                $total_approved_plan += (float)$it['approved_plan'];
            }

            $c_start = $it['coverage_start'] ?? '';
            $c_end = $it['coverage_end'] ?? '';

            if (!empty($c_start) && !empty($c_end)) {
                $raw_start_dates[] = $c_start;
                $raw_end_dates[] = $c_end;
            }
        }

        if (!empty($raw_start_dates) && !empty($raw_end_dates)) {
            $data_coverage = date('M d, Y', strtotime(min($raw_start_dates))) . " to " . date('M d, Y', strtotime(max($raw_end_dates)));
        } else {
            $data_coverage = "As of current billing";
        }

        $approved_plan_display = ($total_approved_plan > 0) ? "₱ " . number_format($total_approved_plan, 2, '.', ',') : "₱ 0.00";
        $current_charges_display = "₱ " . number_format($total_current_charges, 2, '.', ',');
        $total_final_dm_display = number_format($total_final_dm, 2, '.', ',');

        $defaults = getDefaultEmailContent(
            $account_number, 
            $dm['company'] ?? $recipient_name, 
            $recipient_name, 
            $employee_id, 
            $mobile_number, 
            $data_coverage, 
            $approved_plan_display, 
            $current_charges_display, 
            $total_final_dm_display
        );

        // 1. Generate Debit Memo PDF Attachment
        require_once 'pdf_generator.php';
        $pdf_result = createDebitMemoPDF($dm_id, $conn, $breakdown_item_ids, $start_date, $end_date);
        $attachments = [];

        if (is_array($pdf_result) && count($pdf_result) == 2) {
            $pdf_obj = $pdf_result[0];
            $acc_num = $pdf_result[1];
            $pdf_temp_path = tempnam(sys_get_temp_dir(), 'dm_pdf_');
            $pdf_obj->Output('F', $pdf_temp_path);
            $attachments[] = [
                'path' => $pdf_temp_path,
                'name' => 'Debit_Memo_' . $acc_num . '.pdf'
            ];
        }

        // 2. FETCH SOA ATTACHMENT DETAILS FOR PREVIEW
        $soa_query = "
            SELECT DISTINCT pdf.filename 
            FROM debit_memo_items dmi
            JOIN pdf_extracted_details pdf ON pdf.account_number = ?
            WHERE dmi.dm_id = ?
        ";
        $soa_params = [$account_number, $dm_id];

        if (!empty($breakdown_item_ids)) {
            $placeholders = implode(',', array_fill(0, count($breakdown_item_ids), '?'));
            $soa_query .= " AND dmi.id IN ($placeholders)";
            foreach ($breakdown_item_ids as $iid) {
                $soa_params[] = (int)$iid;
            }
        } elseif (!empty($start_date) && !empty($end_date)) {
            $soa_query .= " AND dmi.coverage_start >= ? AND dmi.coverage_end <= ?";
            $soa_params[] = $start_date;
            $soa_params[] = $end_date;
        }

        $soa_query .= " AND ABS(DATEDIFF(dmi.coverage_end, STR_TO_DATE(SUBSTRING_INDEX(pdf.billing_period, ' - ', -1), '%Y-%m-%d'))) <= 5
                        AND (
                            pdf.mobile_number IS NULL 
                            OR pdf.mobile_number = '' 
                            OR pdf.mobile_number = 'N/A' 
                            OR RIGHT(REGEXP_REPLACE(pdf.mobile_number, '[^0-9]', ''), 10) = RIGHT(REGEXP_REPLACE(dmi.mobile_number, '[^0-9]', ''), 10)
                        )";

        $soa_stmt = $conn->prepare($soa_query);
        $soa_stmt->execute($soa_params);
        $soa_files = $soa_stmt->fetchAll(PDO::FETCH_ASSOC);

        $seen_soa = [];
        foreach ($soa_files as $soa) {
            if (!empty($soa['filename']) && !isset($seen_soa[$soa['filename']])) {
                $seen_soa[$soa['filename']] = true;
                $attachments[] = [
                    'path' => $soa['filename'], // gagamitin bilang identifier sa modal
                    'name' => $soa['filename']
                ];
            }
        }

        dm_json_out([
            'status' => 'success',
            'recipient_email' => $recipient_email,
            'cc_emails' => $rcp['cc'],
            'subject' => $defaults['subject'],
            'html_content' => $defaults['body'],
            'attachments' => $attachments
        ]);
        exit;
    }
}

// -------------------------------------------------------------------------
// AJAX HANDLER FOR ACCOUNT DETAILS (AUTOFILL IN ADD/EDIT MODAL)
// -------------------------------------------------------------------------
if (isset($_GET['account_number'])) {
    $acc = $_GET['account_number'];
    $stmt = $conn->prepare("SELECT company, assignee_name, mobile_number, carrier_name FROM debit_memos dm 
                            JOIN debit_memo_items dmi ON dm.dm_id = dmi.dm_id 
                            WHERE dm.account_number = ? LIMIT 1");
    $stmt->execute([$acc]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    header('Content-Type: application/json');
    echo json_encode($result);
    exit; 
}

// =====================================================
// 1. SETUP PARAMETERS
// =====================================================

$page = max(1, (int)($_GET['page'] ?? 1));

$limit_input = $_GET['limit'] ?? '20';
$search      = trim($_GET['search'] ?? '');
$search_by   = trim($_GET['search_by'] ?? 'all');

$start_date = trim($_GET['start_date'] ?? '');
$end_date   = trim($_GET['end_date'] ?? '');

$selected_telcos = isset($_GET['telcos'])
    ? array_map('trim', (array)$_GET['telcos'])
    : [];

$selected_companies = isset($_GET['companies'])
    ? array_map('trim', (array)$_GET['companies'])
    : [];

// Account Type (Account Mapping) + readiness filters
$selected_types = isset($_GET['types'])
    ? array_values(array_unique(array_filter(array_map('trim', (array)$_GET['types']), 'strlen')))
    : [];
$f_complete = !empty($_GET['f_complete']);   // valid email + has data
$f_soa      = !empty($_GET['f_soa']);        // has a matching SOA
$f_excess   = !empty($_GET['f_excess']);     // excess charges of PHP 1.00 or more


// =====================================================
// 2. VALIDATE DATE INPUTS
// =====================================================

function isValidFilterDate($date)
{
    if ($date === '') {
        return true;
    }

    $parsed = DateTime::createFromFormat('!Y-m-d', $date);

    return $parsed !== false
        && $parsed->format('Y-m-d') === $date;
}

if (!isValidFilterDate($start_date)) {
    $start_date = '';
}

if (!isValidFilterDate($end_date)) {
    $end_date = '';
}

// Swap dates if From is later than To
if (
    $start_date !== '' &&
    $end_date !== '' &&
    $start_date > $end_date
) {
    [$start_date, $end_date] = [$end_date, $start_date];
}

$eff_start = $start_date !== ''
    ? $start_date
    : '1900-01-01';

$eff_end = $end_date !== ''
    ? $end_date
    : '2999-12-31';


// =====================================================
// 3. PAGINATION
// =====================================================

$limit = ($limit_input === 'ALL')
    ? 999999
    : (
        in_array((int)$limit_input, [20, 50, 100], true)
            ? (int)$limit_input
            : 20
    );

$offset = ($page - 1) * $limit;


// =====================================================
// 4. LOAD VALID CARRIERS FROM DATABASE
// =====================================================

$telco_stmt = $conn->query("
    SELECT DISTINCT TRIM(carrier_name) AS carrier
    FROM debit_memo_items
    WHERE carrier_name IS NOT NULL
      AND TRIM(carrier_name) <> ''
    ORDER BY carrier ASC
");

$allowed_telcos = $telco_stmt->fetchAll(PDO::FETCH_COLUMN);

// Keep only carriers that exist in the database
$selected_telcos = array_values(
    array_intersect($selected_telcos, $allowed_telcos)
);


// =====================================================
// 5. CLEAN COMPANY FILTER
// =====================================================

$selected_companies = array_values(
    array_unique(
        array_filter(
            $selected_companies,
            fn($company) => $company !== ''
        )
    )
);


// =====================================================
// 6. COVERAGE SUBQUERY
// =====================================================

$filteredSubQuery = "
    SELECT
        dmi.dm_id,

        GROUP_CONCAT(
            DISTINCT TRIM(dmi.carrier_name)
            SEPARATOR '|'
        ) AS carrier_names,

        MIN(dmi.coverage_start) AS start_date,

        MAX(dmi.coverage_end) AS end_date,

        SUM(
            CASE
                WHEN dmi.coverage_start >= '" . DM_NEW_TEMPLATE_START . "'
                THEN GREATEST(0, GREATEST(0, COALESCE(dmi.current_charges, 0) - COALESCE(dmi.approved_plan, 0)) - COALESCE(dmi.add_ons, 0))
                ELSE COALESCE(CAST(dmi.debit_memo_details AS DECIMAL(12,2)), 0) - COALESCE(dmi.add_ons, 0)
            END
        ) AS filtered_total,

        COUNT(DISTINCT dmi.id) AS total_items_count,

        SUM(
            CASE
                WHEN EXISTS (
                    SELECT 1
                    FROM pdf_extracted_details pdf

                    INNER JOIN debit_memos dm_soa
                        ON pdf.account_number = dm_soa.account_number

                    WHERE dm_soa.dm_id = dmi.dm_id

                      AND ABS(
                          DATEDIFF(
                              dmi.coverage_end,
                              STR_TO_DATE(
                                  SUBSTRING_INDEX(
                                      pdf.billing_period,
                                      ' - ',
                                      -1
                                  ),
                                  '%Y-%m-%d'
                              )
                          )
                      ) <= 5

                      AND (
                          pdf.mobile_number IS NULL
                          OR pdf.mobile_number = ''
                          OR pdf.mobile_number = 'N/A'

                          OR RIGHT(
                              REGEXP_REPLACE(
                                  pdf.mobile_number,
                                  '[^0-9]',
                                  ''
                              ),
                              10
                          ) = RIGHT(
                              REGEXP_REPLACE(
                                  dmi.mobile_number,
                                  '[^0-9]',
                                  ''
                              ),
                              10
                          )
                      )
                )
                THEN 1
                ELSE 0
            END
        ) AS matched_soa_count

    FROM debit_memo_items dmi

    WHERE dmi.coverage_start >= :where_start
      AND dmi.coverage_end <= :where_end

    GROUP BY dmi.dm_id
";


// =====================================================
// 7. INITIALIZE QUERY PARAMETERS
// =====================================================

$params = [
    'where_start' => $eff_start,
    'where_end'   => $eff_end
];

$whereClause = " WHERE 1=1 ";


// =====================================================
// 8. SEARCH FILTER
// =====================================================

$searchFields = [
    'account_number' => 'dm.account_number',
    'company'        => $coExpr,
    'carrier'        => 'sub.carrier_names'
];

if ($search !== '') {

    if ($search_by === 'phone_number') {

        $whereClause .= "
            AND EXISTS (
                SELECT 1
                FROM debit_memo_items si
                WHERE si.dm_id = dm.dm_id
                  AND si.mobile_number LIKE :search
            )
        ";

        $params['search'] = "%{$search}%";

    } elseif (isset($searchFields[$search_by])) {

        $whereClause .= "
            AND {$searchFields[$search_by]} LIKE :search
        ";

        $params['search'] = "%{$search}%";

    } else {

        $whereClause .= "
            AND (
                dm.account_number LIKE :search_account
                OR {$coExpr} LIKE :search_company
                OR sub.carrier_names LIKE :search_carrier

                OR EXISTS (
                    SELECT 1
                    FROM debit_memo_items si
                    WHERE si.dm_id = dm.dm_id
                      AND si.mobile_number LIKE :search_phone
                )
            )
        ";

        $params['search_account'] = "%{$search}%";
        $params['search_company'] = "%{$search}%";
        $params['search_carrier'] = "%{$search}%";
        $params['search_phone']   = "%{$search}%";
    }
}


// =====================================================
// 9. TELCO / CARRIER CHECKBOX FILTER
// =====================================================

if (!empty($selected_telcos)) {

    $telcoConditions = [];

    foreach ($selected_telcos as $i => $telco) {

        $key = "telco_{$i}";

        // Match an exact carrier name in the aggregated list
        $telcoConditions[] = "
            CONCAT('|', sub.carrier_names, '|')
            LIKE :{$key}
        ";

        $params[$key] = '%|' . $telco . '|%';
    }

    $whereClause .= "
        AND (
            " . implode(' OR ', $telcoConditions) . "
        )
    ";
}


// =====================================================
// 10. COMPANY CHECKBOX FILTER
// =====================================================

if (!empty($selected_companies)) {

    $companyPlaceholders = [];

    foreach ($selected_companies as $i => $company) {

        $key = "company_{$i}";

        $companyPlaceholders[] = ":{$key}";
        $params[$key] = $company;
    }

    $whereClause .= "
        AND {$coExpr} IN (
            " . implode(', ', $companyPlaceholders) . "
        )
    ";
}


// =====================================================
// 10b. ACCOUNT TYPE / SOA / EXCESS / COMPLETE DETAILS
// =====================================================

$has_type_col = false;
try { $has_type_col = (bool)$conn->query("SHOW COLUMNS FROM account_emails LIKE 'account_type'")->fetch(); } catch (Throwable $e) {}

if (!empty($selected_types) && $has_type_col) {
    $typePh = [];
    foreach ($selected_types as $i => $tp) { $typePh[] = ":type_{$i}"; $params["type_{$i}"] = $tp; }
    $whereClause .= "
        AND TRIM(dm.account_number) IN (
            SELECT TRIM(ae_t.account_number) FROM account_emails ae_t
            WHERE TRIM(ae_t.account_type) IN (" . implode(', ', $typePh) . ")
        )
    ";
}
if ($f_soa)    { $whereClause .= " AND sub.matched_soa_count > 0 "; }
if ($f_excess) { $whereClause .= " AND sub.filtered_total >= 1 "; }

if ($f_complete) {
    // Complete = has data in the range AND a valid recipient email (same rule the email sending uses)
    $candStmt = $conn->prepare("
        SELECT dm.dm_id, dm.account_number
        FROM debit_memos dm
        INNER JOIN ({$filteredSubQuery}) sub ON dm.dm_id = sub.dm_id
        {$coJoin}
        {$whereClause}
    ");
    $candStmt->execute($params);
    $cand_rows = $candStmt->fetchAll(PDO::FETCH_ASSOC);

    $cand_accs = [];
    foreach ($cand_rows as $cr) { $cand_accs[trim((string)$cr['account_number'])] = true; }
    $ok_accs = [];
    foreach (array_chunk(array_keys($cand_accs), 800) as $chunk) {
        $mst = $conn->prepare("SELECT * FROM account_emails WHERE TRIM(account_number) IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")");
        $mst->execute($chunk);
        foreach ($mst->fetchAll(PDO::FETCH_ASSOC) as $ae) {
            $rcp_f = dm_recipients($ae);
            if ($rcp_f['to'] !== '' && filter_var($rcp_f['to'], FILTER_VALIDATE_EMAIL)) { $ok_accs[trim((string)$ae['account_number'])] = true; }
        }
    }
    $ok_ids = [];
    foreach ($cand_rows as $cr) {
        if (isset($ok_accs[trim((string)$cr['account_number'])])) $ok_ids[] = (int)$cr['dm_id'];
    }
    $whereClause .= !empty($ok_ids) ? " AND dm.dm_id IN (" . implode(',', $ok_ids) . ") " : " AND 1=0 ";
}


// =====================================================
// 11. COUNT QUERY
// =====================================================

$countSql = "
    SELECT COUNT(*)

    FROM debit_memos dm

    INNER JOIN (
        {$filteredSubQuery}
    ) sub
        ON dm.dm_id = sub.dm_id

    {$coJoin}

    {$whereClause}
";

$countStmt = $conn->prepare($countSql);
$countStmt->execute($params);

$total_rows = (int)$countStmt->fetchColumn();

$total_pages = $total_rows > 0
    ? (int)ceil($total_rows / $limit)
    : 1;

// Prevent an out-of-range page from showing empty results
if ($page > $total_pages) {
    $page = $total_pages;
    $offset = ($page - 1) * $limit;
}


// =====================================================
// 12. SORTING
// =====================================================

$sort_by = $_GET['sort'] ?? 'created_at';

$sort_dir = (
    strtolower($_GET['dir'] ?? 'desc') === 'asc'
)
    ? 'ASC'
    : 'DESC';

$sort_map = [
    '1'          => 'dm.account_number',
    '2'          => $coExpr,
    '3'          => 'sub.carrier_names',
    '4'          => 'sub.start_date',
    '5'          => 'sub.filtered_total',
    'created_at' => 'dm.created_at'
];

$order_col = $sort_map[$sort_by] ?? 'dm.created_at';


// =====================================================
// 13. MAIN QUERY
// =====================================================

$sql = "
    SELECT
        dm.*,
        {$coExpr} AS company,

        sub.carrier_names,
        sub.start_date,
        sub.end_date,

        sub.filtered_total AS sum_debit_memo_details,

        sub.matched_soa_count,
        sub.total_items_count

    FROM debit_memos dm

    INNER JOIN (
        {$filteredSubQuery}
    ) sub
        ON dm.dm_id = sub.dm_id

    {$coJoin}

    {$whereClause}

    ORDER BY {$order_col} {$sort_dir}

    LIMIT {$limit}
    OFFSET {$offset}
";

$stmt = $conn->prepare($sql);
$stmt->execute($params);

$memos = $stmt->fetchAll(PDO::FETCH_ASSOC);

ob_start();
?>
<style>
    .fixed-layout-container { font-size: 12px !important; }
    .fixed-layout-container input, 
    .fixed-layout-container button, 
    .fixed-layout-container select,
    .fixed-layout-container a {
        font-size: 12px !important;
        height: 32px !important; 
        padding-top: 4px !important;
        padding-bottom: 4px !important;
    }
    #dmListTable { table-layout: fixed; width: 100%; }
    #dmListTable th, #dmListTable td { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }

    /* Filters dropdown: tighter list. The 32px height above also hit the checkboxes, which made every row tall. */
    #unifiedFilterMenu { padding: 0.75rem !important; }
    #unifiedFilterMenu > div + div { margin-top: 0.6rem !important; }
    #unifiedFilterMenu input[type="checkbox"] { height: 14px !important; width: 14px !important; min-width: 14px; padding: 0 !important; }
    #unifiedFilterMenu label.flex { padding-top: 2px !important; padding-bottom: 2px !important; gap: 0.4rem !important; }
    #unifiedFilterMenu .space-y-1 > * + *, #unifiedFilterMenu .space-y-1\.5 > * + * { margin-top: 0.15rem !important; }
    #unifiedFilterMenu .grid { gap: 0.1rem 0.5rem !important; }
</style>

<div class="fixed-layout-container p-2">
    <div class="bg-white p-2 rounded-lg shadow-sm border border-gray-100 mb-0">
        <form method="GET" action="" class="flex flex-col md:flex-row gap-3 items-center justify-between">
            <input type="hidden" name="limit" value="<?= htmlspecialchars($limit_input, ENT_QUOTES, 'UTF-8') ?>">
            <div class="relative inline-block text-left">
                <button type="button" onclick="toggleMainGearDropdown(event)" class="px-3 py-1.5 bg-slate-100 text-slate-700 border border-slate-300 rounded-md text-[10px] font-bold hover:bg-slate-200 flex items-center gap-1">
                    <i class="las la-cog text-base"></i> Actions
                </button>

                <div id="mainGearDropdown" class="hidden absolute left-0 mt-1 w-52 bg-white border border-gray-200 rounded-xl shadow-xl z-50 py-1.5 overflow-hidden">
                    <?php if ($_SESSION['role'] === 'superadmin' || $_SESSION['role'] === 'admin'): ?>
                        <button type="button" onclick="openAddEditModal(activeDmId || ''); closeMainGearDropdown();" class="w-full text-left px-4 py-2.5 text-xs text-indigo-700 font-semibold hover:bg-indigo-50 hover:text-indigo-900 flex items-center transition-colors border-l-4 border-transparent hover:border-indigo-600">
                            <i class="las la-plus mr-2.5 text-base text-indigo-500"></i> Add New Entry
                        </button>
                        <button type="button" onclick="window.location.href='import_dm.php'" class="w-full text-left px-4 py-2.5 text-xs text-emerald-700 font-semibold hover:bg-emerald-50 hover:text-emerald-900 flex items-center transition-colors border-l-4 border-transparent hover:border-emerald-600">
                            <i class="las la-file-import mr-2.5 text-base text-emerald-500"></i> Import Data
                        </button>
                    <?php endif; ?>

                    <div class="border-t border-gray-100 my-1"></div>
                    <button type="button" onclick="sendEmailSelected(); closeMainGearDropdown();" class="w-full text-left px-4 py-2.5 text-xs text-amber-700 font-semibold hover:bg-amber-50 hover:text-amber-900 flex items-center transition-colors border-l-4 border-transparent hover:border-amber-600">
                        <i class="las la-paper-plane mr-2.5 text-base text-amber-500"></i> Send Selected Email
                    </button>
                    <button type="button" onclick="openEmailHubModal(); closeMainGearDropdown();" class="w-full text-left px-4 py-2.5 text-xs text-teal-700 font-semibold hover:bg-teal-50 hover:text-teal-900 flex items-center transition-colors border-l-4 border-transparent hover:border-teal-600">
                        <i class="las la-paste mr-2.5 text-base text-teal-500"></i> Email Hub (Paste/CSV)
                    </button>
                    <div class="border-t border-gray-100 my-1"></div>

                    <button type="button" onclick="bulkExportPDF(); closeMainGearDropdown();" class="w-full text-left px-4 py-2.5 text-xs text-rose-700 font-semibold hover:bg-rose-50 hover:text-rose-900 flex items-center transition-colors border-l-4 border-transparent hover:border-rose-600">
                        <i class="las la-file-export mr-2.5 text-base text-rose-500"></i> Export PDF
                    </button>

                    <button type="button" onclick="document.getElementById('pasteExportModal').classList.remove('hidden'); closeMainGearDropdown();" class="w-full text-left px-4 py-2.5 text-xs text-blue-700 font-semibold hover:bg-blue-50 hover:text-blue-900 flex items-center transition-colors border-l-4 border-transparent hover:border-blue-600">
                        <i class="las la-clipboard-list mr-2.5 text-base text-blue-500"></i> Paste Export
                    </button>

                    <?php if ($_SESSION['role'] === 'superadmin'): ?>
                        <div class="border-t border-gray-100 my-1"></div>
                        <button type="button" onclick="deleteSelected(); closeMainGearDropdown();" class="w-full text-left px-4 py-2.5 text-xs text-red-700 font-semibold hover:bg-red-50 hover:text-red-900 flex items-center transition-colors border-l-4 border-transparent hover:border-red-600">
                            <i class="las la-trash mr-2.5 text-base text-red-500"></i> Delete Selected
                        </button>
                    <?php endif; ?>
                </div>
            </div>

           <div class="flex gap-1.5 w-full md:w-auto items-center flex-wrap md:flex-nowrap">
                <!-- Search Field Selector -->
                <select name="search_by" class="px-2 py-1.5 border border-gray-300 rounded-md text-[10px] bg-gray-50 text-gray-700 font-medium">
                    <option value="all" <?= (isset($search_by) && $search_by == 'all') ? 'selected' : '' ?>>All Fields</option>
                    <option value="account_number" <?= (isset($search_by) && $search_by == 'account_number') ? 'selected' : '' ?>>Account Number</option>
                    <option value="company" <?= (isset($search_by) && $search_by == 'company') ? 'selected' : '' ?>>Company</option>
                    <option value="carrier" <?= (isset($search_by) && $search_by == 'carrier') ? 'selected' : '' ?>>Carrier</option>
                    <option value="phone_number" <?= (isset($search_by) && $search_by == 'phone_number') ? 'selected' : '' ?>>Phone Number</option>
                </select>

                <!-- Search Input Text -->
                <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" class="px-2 py-1.5 border border-gray-300 rounded-md text-[10px] w-full md:w-48 bg-gray-50" placeholder="Search keyword...">

                <!-- UNIFIED FILTER DROPDOWN BUTTON -->
                <div class="relative inline-block text-left">
                    <button type="button" onclick="toggleUnifiedFilterMenu(event)" class="px-3 py-1.5 bg-gray-50 border border-gray-300 rounded-md text-[10px] font-bold text-gray-700 hover:bg-gray-100 flex items-center gap-1.5 shadow-xs">
                        <i class="las la-filter text-sm"></i> Filters <i class="las la-angle-down"></i>
                    </button>

                    <!-- UNIFIED DROPDOWN CONTAINER -->
                    <div id="unifiedFilterMenu" class="hidden absolute right-0 mt-2 w-72 bg-white border border-gray-200 rounded-xl shadow-2xl z-50 p-4 space-y-4 max-h-[80vh] overflow-y-auto">
                        
                        <!-- SECTION 1: DATE COVERAGE -->
                        <div class="space-y-1.5">
                            <label class="block text-[9px] font-bold text-slate-400 uppercase tracking-wider border-b pb-1">Date Coverage</label>
                            <div class="grid grid-cols-2 gap-2 pt-1">
                                <div>
                                    <span class="block text-[9px] text-gray-500 font-semibold mb-0.5">From</span>
                                    <input type="date" name="start_date" value="<?= htmlspecialchars($start_date ?? '') ?>" class="w-full px-2 py-1 border rounded text-[10px] bg-gray-50">
                                </div>
                                <div>
                                    <span class="block text-[9px] text-gray-500 font-semibold mb-0.5">To</span>
                                    <input type="date" name="end_date" value="<?= htmlspecialchars($end_date ?? '') ?>" class="w-full px-2 py-1 border rounded text-[10px] bg-gray-50">
                                </div>
                            </div>
                        </div>

                        <!-- SECTION 2: TELCO (CARRIER) CHECKBOXES -->
                       
<!-- SECTION 2: TELCO (CARRIER) CHECKBOXES -->
<div class="space-y-1.5">
    <label class="block text-[9px] font-bold text-slate-400 uppercase tracking-wider border-b pb-1">
        Telco / Carrier
    </label>

    <div class="grid grid-cols-2 gap-1.5 pt-1">
        <?php
        // Get available carriers directly from the database
        $telco_stmt = $conn->query("
            SELECT DISTINCT TRIM(carrier_name) AS carrier
            FROM debit_memo_items
            WHERE carrier_name IS NOT NULL
              AND TRIM(carrier_name) != ''
            ORDER BY carrier ASC
        ");

        $telcos_list = $telco_stmt->fetchAll(PDO::FETCH_COLUMN);

        $selected_telcos = isset($_GET['telcos'])
            ? array_map('trim', (array) $_GET['telcos'])
            : [];

        foreach ($telcos_list as $t):
            $checked = in_array($t, $selected_telcos, true)
                ? 'checked'
                : '';
        ?>
            <label class="flex items-center gap-2 text-[10px] text-gray-700 cursor-pointer hover:bg-slate-50 p-1 rounded">
                <input
                    type="checkbox"
                    name="telcos[]"
                    value="<?= htmlspecialchars($t, ENT_QUOTES, 'UTF-8') ?>"
                    <?= $checked ?>
                    class="rounded border-gray-300 text-slate-800 focus:ring-0"
                >
                <span class="font-medium">
                    <?= htmlspecialchars($t, ENT_QUOTES, 'UTF-8') ?>
                </span>
            </label>
        <?php endforeach; ?>

        <?php if (empty($telcos_list)): ?>
            <p class="col-span-2 text-[10px] text-gray-400">
                No carriers found.
            </p>
        <?php endif; ?>
    </div>
</div>


                        <!-- SECTION 3: COMPANY CHECKBOXES -->
                        <div class="space-y-1.5">
                            <label class="block text-[9px] font-bold text-slate-400 uppercase tracking-wider border-b pb-1">Company</label>
                            <div class="space-y-1 max-h-36 overflow-y-auto pr-1 pt-1">
                                <?php 
                                $comp_stmt = $conn->query("SELECT DISTINCT {$coExpr} AS company FROM debit_memos dm {$coJoin} WHERE {$coExpr} <> '' ORDER BY company ASC");
                                $all_companies = $comp_stmt->fetchAll(PDO::FETCH_COLUMN);
                                $selected_companies = isset($_GET['companies']) ? (array)$_GET['companies'] : [];
                                foreach($all_companies as $comp): 
                                    $comp_checked = in_array($comp, $selected_companies) ? 'checked' : '';
                                ?>
                                    <label class="flex items-center gap-2 text-[10px] text-gray-700 cursor-pointer hover:bg-slate-50 p-1 rounded">
                                        <input type="checkbox" name="companies[]" value="<?= htmlspecialchars($comp) ?>" <?= $comp_checked ?> class="rounded border-gray-300 text-slate-800 focus:ring-0">
                                        <span class="truncate font-medium" title="<?= htmlspecialchars($comp) ?>"><?= htmlspecialchars($comp) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- SECTION 4: ACCOUNT TYPE (from Account Mapping) -->
                        <div class="space-y-1.5">
                            <label class="block text-[9px] font-bold text-slate-400 uppercase tracking-wider border-b pb-1">Account Type</label>
                            <div class="grid grid-cols-2 gap-1.5 pt-1">
                                <?php
                                $types_list = [];
                                try {
                                    $types_list = $conn->query("SELECT DISTINCT TRIM(account_type) AS t FROM account_emails WHERE account_type IS NOT NULL AND TRIM(account_type) <> '' ORDER BY t ASC")->fetchAll(PDO::FETCH_COLUMN);
                                } catch (Throwable $e) { $types_list = []; }
                                foreach ($types_list as $tp):
                                ?>
                                    <label class="flex items-center gap-2 text-[10px] text-gray-700 cursor-pointer hover:bg-slate-50 p-1 rounded">
                                        <input type="checkbox" name="types[]" value="<?= htmlspecialchars($tp, ENT_QUOTES, 'UTF-8') ?>" <?= in_array($tp, $selected_types, true) ? 'checked' : '' ?> class="rounded border-gray-300 text-slate-800 focus:ring-0">
                                        <span class="font-medium"><?= htmlspecialchars($tp, ENT_QUOTES, 'UTF-8') ?></span>
                                    </label>
                                <?php endforeach; ?>
                                <?php if (empty($types_list)): ?>
                                    <p class="col-span-2 text-[10px] text-gray-400">None found. Set the Account Type in Account Mapping.</p>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- SECTION 5: READY TO SEND -->
                        <div class="space-y-1.5">
                            <label class="block text-[9px] font-bold text-slate-400 uppercase tracking-wider border-b pb-1">Ready to send</label>
                            <div class="space-y-1 pt-1">
                                <label class="flex items-center gap-2 text-[10px] text-gray-700 cursor-pointer hover:bg-slate-50 p-1 rounded">
                                    <input type="checkbox" name="f_complete" value="1" <?= $f_complete ? 'checked' : '' ?> class="rounded border-gray-300 text-slate-800 focus:ring-0">
                                    <span class="font-medium">Only complete details (valid email + has data)</span>
                                </label>
                                <label class="flex items-center gap-2 text-[10px] text-gray-700 cursor-pointer hover:bg-slate-50 p-1 rounded">
                                    <input type="checkbox" name="f_soa" value="1" <?= $f_soa ? 'checked' : '' ?> class="rounded border-gray-300 text-slate-800 focus:ring-0">
                                    <span class="font-medium">Only with SOA</span>
                                </label>
                                <label class="flex items-center gap-2 text-[10px] text-gray-700 cursor-pointer hover:bg-slate-50 p-1 rounded">
                                    <input type="checkbox" name="f_excess" value="1" <?= $f_excess ? 'checked' : '' ?> class="rounded border-gray-300 text-slate-800 focus:ring-0">
                                    <span class="font-medium">Only with excess charges (skip below &#8369;1.00)</span>
                                </label>
                            </div>
                        </div>

                        <!-- APPLY BUTTON INSIDE DROPDOWN -->
                        <div class="pt-2 border-t flex gap-2">
                            <button type="submit" class="w-full bg-slate-800 text-white py-1.5 rounded-md text-[10px] font-bold hover:bg-slate-900 transition-all shadow-xs">
                                Apply Filters
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Search & Reset Action Buttons -->
                <button type="submit" class="bg-slate-800 text-white px-3.5 py-1.5 rounded-md text-[10px] font-bold hover:bg-slate-900 transition-all shadow-xs">Search</button>
                
                <a href="list_dm.php" title="Reset All Filters" class="px-2.5 py-1.5 bg-gray-100 text-gray-600 border border-gray-300 rounded-md text-[10px] font-bold hover:bg-gray-200 flex items-center transition-all">
                    <i class="las la-redo-alt text-sm"></i>
                </a>
            </div>
        </form>
    </div>
</div>

<div class="flex flex-wrap justify-between items-center my-0 gap-0 bg-white p-1 rounded-lg border border-gray-100 shadow-sm">
  <form method="GET" action="list_dm.php" class="flex items-center gap-2">
    <input type="hidden" name="search_by" value="<?= htmlspecialchars($search_by) ?>">
    <input type="hidden" name="search" value="<?= htmlspecialchars($search) ?>">
    <input type="hidden" name="start_date" value="<?= htmlspecialchars($start_date) ?>">
    <input type="hidden" name="end_date" value="<?= htmlspecialchars($end_date) ?>">
        <input type="hidden" name="sort" value="<?= htmlspecialchars($sort_by, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="dir" value="<?= strtolower($sort_dir) ?>">
        <?php foreach ($selected_telcos as $telco): ?>
            <input type="hidden" name="telcos[]" value="<?= htmlspecialchars($telco, ENT_QUOTES, 'UTF-8') ?>">
        <?php endforeach; ?>
        <?php foreach ($selected_companies as $company): ?>
            <input type="hidden" name="companies[]" value="<?= htmlspecialchars($company, ENT_QUOTES, 'UTF-8') ?>">
        <?php endforeach; ?>
        <?php foreach ($selected_types as $tp_h): ?>
            <input type="hidden" name="types[]" value="<?= htmlspecialchars($tp_h, ENT_QUOTES, 'UTF-8') ?>">
        <?php endforeach; ?>
        <?php foreach (['f_complete' => $f_complete, 'f_soa' => $f_soa, 'f_excess' => $f_excess] as $fk => $fv): if ($fv): ?>
            <input type="hidden" name="<?= $fk ?>" value="1">
        <?php endif; endforeach; ?>

    <span class="text-[11px] font-bold text-gray-500 uppercase">Show</span>
    <select name="limit" onchange="dmSubmit(this.form)" class="px-1 py-1 border rounded-md text-xs bg-gray-50">
        <option value="20"  <?= $limit_input == '20'  ? 'selected' : '' ?>>20</option>
        <option value="50"  <?= $limit_input == '50'  ? 'selected' : '' ?>>50</option>
        <option value="100" <?= $limit_input == '100' ? 'selected' : '' ?>>100</option>
        <option value="ALL" <?= $limit_input == 'ALL' ? 'selected' : '' ?>>All</option>
    </select>
  </form>

  <nav class="inline-flex items-center -space-x-px">
    <?php
    $query_params = http_build_query([
        'limit'      => $limit_input,
        'search_by'  => $search_by,
        'search'     => $search,
        'start_date' => $start_date,
        'end_date'   => $end_date,
        'telcos'     => $selected_telcos,
        'companies'  => $selected_companies,
        'types'      => $selected_types,
        'f_complete' => $f_complete ? 1 : null,
        'f_soa'      => $f_soa ? 1 : null,
        'f_excess'   => $f_excess ? 1 : null
    ]);
    ?>
    <a href="?page=1&<?= $query_params ?>" class="px-3 py-1 text-xs text-gray-500 bg-white border border-gray-300 rounded-l-md hover:bg-gray-100">First</a>
    
    <?php
    $start = max(1, $page - 2);
    $end = min($total_pages, $start + 4);
    if ($end - $start < 4) $start = max(1, $end - 4);
    
    for ($i = $start; $i <= $end; $i++): ?>
        <a href="?page=<?= $i ?>&<?= $query_params ?>" 
           class="px-3 py-1 text-xs border border-gray-300 <?= $page == $i ? 'text-white bg-blue-600' : 'text-gray-500 bg-white hover:bg-gray-100' ?>">
           <?= $i ?>
        </a>
    <?php endfor; ?>
    
    <a href="?page=<?= $total_pages ?>&<?= $query_params ?>" class="px-3 py-1 text-xs text-gray-500 bg-white border border-gray-300 rounded-r-md hover:bg-gray-100">Last</a>
  </nav>
</div>

<?php
$current_params = [
    'search_by' => $search_by,
    'search' => $search,
    'start_date' => $start_date,
    'end_date' => $end_date,
    'limit' => $limit_input,
    'telcos' => $selected_telcos,
    'companies' => $selected_companies,
    'types' => $selected_types,
    'f_complete' => $f_complete ? 1 : null,
    'f_soa' => $f_soa ? 1 : null,
    'f_excess' => $f_excess ? 1 : null
];
$base_query = http_build_query($current_params);
?>

<div class="bg-white rounded-lg shadow-sm border border-gray-100 overflow-hidden flex flex-col h-[calc(100vh-180px)]">
    <div class="overflow-y-auto flex-grow">
        <table id="dmListTable" class="w-full text-left border-collapse">
            <thead class="bg-gray-50">
                <tr class="border-b text-gray-900 text-xs font-bold uppercase tracking-wider">
                    <th class="pl-6 py-3 w-10 sticky top-0 bg-gray-50 z-10">
                        <input type="checkbox" id="selectAll" onclick="toggleSelectAll(this)">
                    </th>
                    <th class="py-3 px-2 sticky top-0 bg-gray-50 z-10 cursor-pointer hover:text-black" onclick="dmGo('?sort=1&dir=<?= ($sort_dir == 'ASC' ? 'desc' : 'asc') . '&' . $base_query ?>')">
                        Account Number &uarr;&darr;
                    </th>
                    <th class="py-3 px-2 sticky top-0 bg-gray-50 z-10 cursor-pointer hover:text-black" onclick="dmGo('?sort=2&dir=<?= ($sort_dir == 'ASC' ? 'desc' : 'asc') . '&' . $base_query ?>')">
                        Company &uarr;&darr;
                    </th>
                    <th class="py-3 px-2 sticky top-0 bg-gray-50 z-10 cursor-pointer hover:text-black" onclick="dmGo('?sort=3&dir=<?= ($sort_dir == 'ASC' ? 'desc' : 'asc') . '&' . $base_query ?>')">
                        Carrier &uarr;&darr;
                    </th>
                    <th class="py-3 px-2 sticky top-0 bg-gray-50 z-10 cursor-pointer hover:text-black" onclick="dmGo('?sort=4&dir=<?= ($sort_dir == 'ASC' ? 'desc' : 'asc') . '&' . $base_query ?>')">
                        Date Covered &uarr;&darr;
                    </th>
                    <th class="dm-final-th py-3 px-2 sticky top-0 bg-gray-50 z-10 text-center cursor-pointer hover:text-black" onclick="dmGo('?sort=5&dir=<?= ($sort_dir == 'ASC' ? 'desc' : 'asc') . '&' . $base_query ?>')">
                        FINAL EXCESS CHARGES &uarr;&darr;
                    </th>
                    <th class="py-3 px-2 sticky top-0 bg-gray-50 z-10 text-center">SOA</th>
                    <th class="pr-3 py-3 sticky top-0 bg-gray-50 z-10 text-center">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y text-sm text-gray-600">
                <?php 
                function getCarrierBadge($carrierName) {
                    $name = strtoupper($carrierName);
                    $colors = [
                        'GLOBE'    => 'bg-blue-100 text-blue-700 border-blue-200',
                        'SMART'    => 'bg-green-100 text-green-700 border-green-200',
                        'DITO'     => 'bg-red-100 text-red-700 border-red-200',
                        'CONVERGE' => 'bg-purple-100 text-purple-700 border-purple-200'
                    ];
                    $shortName = 'OTHER';
                    if (strpos($name, 'GLOBE') !== false) $shortName = 'GLOBE';
                    elseif (strpos($name, 'SMART') !== false) $shortName = 'SMART';
                    elseif (strpos($name, 'DITO') !== false) $shortName = 'DITO';
                    elseif (strpos($name, 'CONVERGE') !== false) $shortName = 'CONVERGE';

                    $style = isset($colors[$shortName]) ? $colors[$shortName] : 'bg-gray-100 text-gray-600 border-gray-200';
                    return '<span class="px-2 py-0.5 rounded-full text-[9px] font-bold uppercase border ' . $style . '">' . $shortName . '</span>';
                }
                foreach ($memos as $row): 
                ?>
                <tr class="hover:bg-gray-50">
                    <td class="pl-6 py-3">
                        <input type="checkbox" class="dm-checkbox" value="<?= $row['dm_id'] ?>">
                    </td>
                    <td class="py-3 px-4 font-semibold text-gray-900">
                        <span title="Company: <?= htmlspecialchars($row['company']) ?>&#10;Assignee: <?= htmlspecialchars($row['assignee_name']) ?>">
                            <?= htmlspecialchars($row['account_number']) ?>
                        </span>
                    </td>
                    <td class="py-3 px-4"><?= htmlspecialchars($row['company']) ?></td>
                    <td class="py-3 px-4 space-y-1">
                        <?php 
                        $carriers = explode('|', $row['carrier_names']);
                        foreach ($carriers as $c) {
                            $trimmedCarrier = trim($c);
                            if (!empty($trimmedCarrier)) {
                                echo getCarrierBadge($trimmedCarrier) . ' ';
                            }
                        }
                        ?>
                    </td>
                    <td class="dm-date py-3 px-4 whitespace-nowrap">
                        <?= $row['start_date'] ? date('M d Y', strtotime($row['start_date'])) : '-' ?><span class="dm-to">TO</span><?= $row['end_date'] ? date('M d Y', strtotime($row['end_date'])) : '-' ?>
                    </td>
                    <td class="py-3 px-4 text-center">
                        <?php 
                            // Final Excess Charges (<=2025: Final DM | 2026+: Final Excess Charges)
                            $total = isset($row['sum_debit_memo_details']) ? $row['sum_debit_memo_details'] : 0;
                            echo '<span class="bd-pill bd-pill-amber">₱' . number_format($total, 2) . '</span>';
                        ?>
                    </td>
                   <td class="py-3 px-4 text-center">
                        <?php 
                        $matched_soa = isset($row['matched_soa_count']) ? (int)$row['matched_soa_count'] : 0;
                        $total_items = isset($row['total_items_count']) ? (int)$row['total_items_count'] : 0;

                        if ($total_items > 0): 
                            if ($matched_soa > 0):
                        ?>
                                <span class="px-2 py-0.5 rounded text-[9px] font-bold bg-green-100 text-green-700 border border-green-200">
                                    <?= $matched_soa ?>/<?= $total_items ?> SOA
                                </span>
                            <?php else: ?>
                                <span class="px-2 py-0.5 rounded text-[9px] font-bold bg-amber-50 text-amber-700 border border-amber-200">
                                    0/<?= $total_items ?> SOA
                                </span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="px-2 py-0.5 rounded text-[9px] font-bold bg-gray-100 text-gray-500 border border-gray-200">-</span>
                        <?php endif; ?>
                    </td>
                    <td class="pr-6 py-3 text-center">
                        <div class="flex items-center justify-center gap-4">
                            <button type="button" onclick="openBreakdownModal(event, <?= (int)$row['dm_id'] ?>, '<?= htmlspecialchars($row['account_number'], ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars($row['company'], ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars(isset($row['assignee_name']) ? $row['assignee_name'] : '', ENT_QUOTES, 'UTF-8') ?>')" class="text-blue-600 hover:text-blue-800 transition">
                                <i class="las la-list-alt text-xl"></i>
                            </button>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
        $dm_from = $total_rows > 0 ? $offset + 1 : 0;
        $dm_to   = $total_rows > 0 ? min($offset + count($memos), $total_rows) : 0;
    ?>
    <div class="dm-footer">
        <div class="dm-footer-info">
            <span class="dm-info-ico"><i class="las la-info"></i></span>
            <span>Showing <?= $dm_from ?>&ndash;<?= $dm_to ?> of <?= number_format($total_rows) ?> records</span>
        </div>
        <div class="dm-pg">
            <a href="?page=<?= max(1, $page - 1) ?>&<?= $query_params ?>" title="Previous"><i class="las la-angle-left"></i></a>
            <span class="dm-pg-cur"><?= $page ?></span>
            <a href="?page=<?= min($total_pages, $page + 1) ?>&<?= $query_params ?>" title="Next"><i class="las la-angle-right"></i></a>
        </div>
    </div>
</div>

<!-- BREAKDOWN MODAL -->
<div id="breakdownModal" class="hidden fixed inset-0 flex items-center justify-center z-50">
    <div class="bd-card w-[98%] max-w-[1600px] flex flex-col">
        <div class="bd-head">
            <div class="bd-id">
                <div class="bd-avatar"><i class="las la-user"></i></div>
                <div>
                    <h3 id="modalAccountNumber"></h3>
                    <p id="modalCompany"></p>
                </div>
            </div>
            <div class="bd-actions">
                <?php if ($_SESSION['role'] === 'superadmin' || $_SESSION['role'] === 'admin'): ?>
                    <button type="button" onclick="deleteSelectedItems()" class="bd-btn bd-btn-soft"><i class="las la-trash"></i> DELETE SELECTED</button>
                <?php endif; ?>
                <button type="button" onclick="sendEmailBreakdownSelected()" class="bd-btn bd-btn-warn"><i class="las la-paper-plane"></i> SEND EMAIL</button>
                <button type="button" onclick="exportSelectedItems()" class="bd-btn bd-btn-ok"><i class="las la-download"></i> EXPORT SELECTED</button>
                <button type="button" onclick="closeBreakdownModal(event)" class="bd-btn bd-btn-close"><i class="las la-times"></i> CLOSE</button>
            </div>
        </div>

        <!-- BREAKDOWN TABS -->
        <div class="bd-tabs">
            <button type="button" id="tabBreakdownLegacy" onclick="setBreakdownTab('legacy')" class="bd-tab" title="Coverage up to Dec 31, 2025 (old columns)"><i class="las la-calendar"></i> 2025 &ndash; LEGACY COMPUTATION <span id="cntBreakdownLegacy" class="bd-count"></span></button>
            <button type="button" id="tabBreakdownNew" onclick="setBreakdownTab('new')" class="bd-tab active" title="Coverage from Jan 1, 2026 (new columns)"><i class="las la-calendar"></i> 2026 &ndash; UPDATED COMPUTATION <span id="cntBreakdownNew" class="bd-count"></span></button>
            <div class="bd-search"><i class="las la-search"></i><input id="bdSearch" type="text" placeholder="Search records..." oninput="bdSearchChanged()" autocomplete="off"></div>
        </div>

        <div class="bd-panel">
            <div class="bd-scroll">
            <table class="w-full text-left border-separate border-spacing-0 text-[10px]">
                <thead id="theadNew" class="text-black uppercase font-bold sticky top-0 z-10">
                    <tr>
                        <th class="p-2 text-center" style="background-color: #6D9EEB;"><input type="checkbox" id="modalSelectAll" class="modal-select-all" onclick="toggleModalCheckboxes(this)"></th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #FFE599;"><i class="las la-calendar bd-ico"></i>Coverage Date</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #FFE599;"><i class="las la-phone bd-ico"></i>Mobile Number</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #FFE599;"><i class="las la-file-alt bd-ico"></i>Approved Plan</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-chart-bar bd-ico"></i>MSF (GLOBE / MRC (SMART)</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-file-alt bd-ico"></i>OTHER CHARGES / PHONE AMORTIZATION</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-phone bd-ico"></i>Local (Call/Text)</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-envelope bd-ico"></i>NDD</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-envelope bd-ico"></i>IDD</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-wifi bd-ico"></i>Roam</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-comment-dots bd-ico"></i>SMS</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-cog bd-ico"></i>GPRS</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-globe bd-ico"></i>Wiz Usage</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-credit-card bd-ico"></i>Loading Charges</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-credit-card bd-ico"></i>VAT</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-calendar bd-ico"></i>OCT</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-credit-card bd-ico"></i>Current Charges</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #93C47D;"><i class="las la-arrow-circle-up bd-ico"></i>EXCESS CHARGES<br><span class="text-[9px] font-semibold normal-case">(CURRENT CHARGES - APPROVED PLAN)</span></th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-plus-circle bd-ico"></i>ADD ONS<br><span class="text-[9px] font-semibold normal-case">(TELCO SYSTEM ERROR ADD ONS)</span></th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #F7F700;"><i class="las la-star bd-ico"></i>FINAL EXCESS CHARGES<br><span class="text-[9px] font-semibold normal-case">(EXCESS CHARGES - ADD ONS)</span></th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-file-invoice bd-ico"></i>SOA</th>
                        <th class="p-2 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-sliders-h bd-ico"></i>ACTION</th>
                    </tr>
                </thead>
                <thead id="theadLegacy" class="hidden text-black uppercase font-bold sticky top-0 z-10" style="background-color: #4A86E8;">
                    <tr class="border-b border-black">
                        <th class="p-2 border border-gray-300 text-center"><input type="checkbox" class="modal-select-all" onclick="toggleModalCheckboxes(this)"></th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #FFE599;"><i class="las la-calendar bd-ico"></i>Coverage Date</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #FFE599;"><i class="las la-phone bd-ico"></i>Mobile Number</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #FFE599;"><i class="las la-file-alt bd-ico"></i>Approved Plan</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-chart-bar bd-ico"></i>MSF (GLOBE / MRC (SMART)</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-plus-circle bd-ico"></i>Debit Adj</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-minus-circle bd-ico"></i>Credit Adj</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-file-alt bd-ico"></i>OTHER CHARGES / PHONE AMORTIZATION</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-phone bd-ico"></i>Local (Call/Text)</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-envelope bd-ico"></i>NDD (National)</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-envelope bd-ico"></i>IDD (International)</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-wifi bd-ico"></i>Roam</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-comment-dots bd-ico"></i>SMS</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-cog bd-ico"></i>GPRS</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-globe bd-ico"></i>Wiz Usage</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-credit-card bd-ico"></i>Loading Charges</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-credit-card bd-ico"></i>VAT</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-calendar bd-ico"></i>OCT</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-credit-card bd-ico"></i>Current Charges</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #4A86E8;"><i class="las la-money-bill-wave bd-ico"></i>Total Amount Due</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #93C47D;"><i class="las la-file-invoice-dollar bd-ico"></i>PROCESSED DM</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #93C47D;"><i class="las la-cogs bd-ico"></i>SYSTEM GENERATED DM</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #F7F700;"><i class="las la-balance-scale bd-ico"></i>DIFFERENCE<br><span class="text-[9px] font-normal">(PROCESSED DM - SYSTEM GENERATED DM)</span></th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #6D9EEB;"><i class="las la-plus-circle bd-ico"></i>ADD ONS</th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #F7F700;"><i class="las la-star bd-ico"></i>FINAL DM<br><span class="text-[9px] font-normal">(PROCESSED DM - ADD ONS)</span></th>
                        <th class="p-2 border border-gray-300 whitespace-normal text-center" style="background-color: #93C47D;"><i class="las la-file-invoice bd-ico"></i>SOA</th>
                        <th class="p-2 border border-gray-300 text-center"><i class="las la-sliders-h bd-ico"></i>ACTION</th>
                    </tr>
                </thead>
                <tbody id="modalContentBody"></tbody>
            </table>
            </div>
            <div class="bd-footer">
                <div class="bd-footer-info"><span class="bd-info-ico"><i class="las la-info"></i></span><span id="bdShowing">Showing 0 records</span></div>
                <div class="bd-pager" id="bdPager"></div>
            </div>
        </div>
    </div>
</div>

<!-- PASTE EXPORT MODAL -->
<div id="pasteExportModal" class="hidden fixed inset-0 bg-gray-900 bg-opacity-50 flex items-center justify-center z-50">
    <div class="bg-white rounded-lg shadow-xl w-[90%] max-w-lg p-6">
        <div class="flex justify-between items-center mb-4">
            <h3 class="font-bold text-lg">Export Paste (Account/Mobile)</h3>
            <button type="button" onclick="closePasteModal()" class="text-gray-500">✕</button>
        </div>
        <form action="export_paste.php" method="POST" id="pasteExportForm">
            <span id="accountCount" class="text-xs font-bold text-blue-600 block mb-1">0 items found</span>
            <textarea id="exportPasteArea" name="accounts" oninput="updateCount()" class="w-full h-40 p-3 border rounded-md text-sm mb-4 bg-gray-50" placeholder="Paste account numbers..." required></textarea>
            <div class="grid grid-cols-2 gap-4 mb-4">
                <div>
                    <label class="block text-xs font-bold text-gray-500 mb-1">START DATE</label>
                    <input type="date" name="startDate" id="exportStartDate" value="" class="w-full p-2 border rounded-md text-sm">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-500 mb-1">END DATE</label>
                    <input type="date" name="endDate" id="exportEndDate" value="" class="w-full p-2 border rounded-md text-sm">
                </div>
            </div>
            <input type="hidden" name="export_type" id="pasteExportType" value="excel">
            <button type="button" onclick="processExportPaste()" class="w-full bg-slate-800 text-white py-2.5 rounded-md font-bold text-sm hover:bg-slate-900">
                Export Records
            </button>
        </form>
    </div>
</div>

<!-- ADD/EDIT MODAL -->
<div id="addEditModal" class="hidden fixed inset-0 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center z-50 p-4">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-6xl max-h-[90vh] flex flex-col overflow-hidden border border-slate-100">
        
        <div class="px-8 py-5 bg-slate-900 text-white flex items-center justify-between">
            <div>
                <h3 id="modalFormTitle" class="font-bold text-lg tracking-wide">Add Debit Memo Item</h3>
                <p class="text-xs text-slate-400 mt-0.5">Fill in the account details and financial breakdown below.</p>
            </div>
            <button type="button" onclick="closeModal()" class="text-slate-400 hover:text-white transition p-2 rounded-lg hover:bg-slate-800">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                </svg>
            </button>
        </div>

        <form id="addEditForm" method="POST" action="save_record.php" novalidate class="flex-1 overflow-y-auto p-8 space-y-6">
            <input type="hidden" id="form_dm_id" name="id" value="">

            <div>
                <h4 class="text-xs font-bold uppercase tracking-wider text-slate-400 mb-3">Account Information</h4>
                <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-5 gap-4 bg-slate-50 p-4 rounded-xl border border-slate-200/60">
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-600 mb-1">Account #</label>
                        <input type="text" name="account_number" list="acc_list" class="w-full p-2.5 bg-white border border-slate-200 rounded-lg text-xs focus:ring-2 focus:ring-slate-900 focus:outline-none transition" onchange="fetchAccountDetails(this.value)" onblur="fetchAccountDetails(this.value)" placeholder="Search/Select..." required>
                        <div id="accFeedback" class="text-[10px] font-medium mt-1"></div>
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-600 mb-1">Company</label>
                        <input type="text" name="company" class="w-full p-2.5 bg-white border border-slate-200 rounded-lg text-xs focus:ring-2 focus:ring-slate-900 focus:outline-none transition" required>
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-600 mb-1">Assignee</label>
                        <input type="text" name="assignee" class="w-full p-2.5 bg-white border border-slate-200 rounded-lg text-xs focus:ring-2 focus:ring-slate-900 focus:outline-none transition">
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-600 mb-1">Mobile #</label>
                        <input type="text" name="mobile_number" class="w-full p-2.5 bg-white border border-slate-200 rounded-lg text-xs focus:ring-2 focus:ring-slate-900 focus:outline-none transition" required>
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-600 mb-1">Carrier</label>
                        <input type="text" name="carrier" list="carrier_input" class="w-full p-2.5 bg-white border border-slate-200 rounded-lg text-xs focus:ring-2 focus:ring-slate-900 focus:outline-none transition" required>
                    </div>
                </div>
            </div>

            <div>
                <h4 class="text-xs font-bold uppercase tracking-wider text-slate-400 mb-3">Coverage Period</h4>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 bg-slate-50 p-4 rounded-xl border border-slate-200/60">
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-600 mb-1">Start Date</label>
                        <input type="date" name="coverage_start" class="w-full p-2.5 bg-white border border-slate-200 rounded-lg text-xs focus:ring-2 focus:ring-slate-900 focus:outline-none transition" required>
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-600 mb-1">End Date</label>
                        <input type="date" name="coverage_end" class="w-full p-2.5 bg-white border border-slate-200 rounded-lg text-xs focus:ring-2 focus:ring-slate-900 focus:outline-none transition" required>
                    </div>
                </div>
            </div>

            <div>
                <h4 class="text-xs font-bold uppercase tracking-wider text-slate-400 mb-3">Financial Breakdown & Summary Columns</h4>
                <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-6 gap-3.5 bg-slate-50 p-4 rounded-xl border border-slate-200/60">
                    <?php 
                    $amounts = [
                        'approve_plan' => 'Approved Plan',
                        'phone_amort' => 'Phone Amortization', 
                        'debit_adj' => 'Debit Adj',
                        'credit_adj' => 'Credit Adj',
                        'other_charges' => 'Other Charges', 
                        'local' => 'Local (Call/Text)',
                        'ndd' => 'NDD (National)', 
                        'idd' => 'IDD (International)', 
                        'roam' => 'Roam', 
                        'sms' => 'SMS',
                        'gprs' => 'GPRS',
                        'wiz_usage' => 'Wiz Usage', 
                        'loading' => 'Loading Charges',
                        'vat' => 'VAT', 
                        'oct' => 'Overseas Comm. Tax',
                        'current_charges' => 'Current Charges', 
                        'excess_charges' => 'Excess Charges (Current - Approved Plan)',
                        'total_amount_due' => 'Total Amount Due',
                        'debit_memo_details' => 'Processed DM',
                        'system_generated_dm' => 'System Generated DM',
                        'difference' => 'Difference (Proc - Sys)',
                        'add_ons' => 'Add Ons',
                        'final_dm' => 'Final DM (Proc - Add)'
                    ];

                    foreach ($amounts as $name => $label): 
                        $isComputed = in_array($name, ['difference', 'final_dm', 'system_generated_dm', 'excess_charges']);
                        $isProcessed = ($name === 'debit_memo_details');
                        
                        $bgClass = 'bg-white';
                        if ($isComputed) $bgClass = 'bg-yellow-50/60 border-yellow-200/80';
                        if ($isProcessed) $bgClass = 'bg-emerald-50/60 border-emerald-200/80';
                    ?>
                        <div data-field="<?= $name ?>" class="p-2.5 rounded-lg border border-slate-200/80 <?= $bgClass ?>">
                            <label data-lbl="<?= $name ?>" class="block text-[10px] font-bold text-slate-500 uppercase tracking-tight mb-1 leading-snug"><?= $label ?></label>
                            <input type="number" step="0.01" name="<?= $name ?>" id="field_<?= $name ?>" 
                                   class="w-full p-2 bg-white border border-slate-200 rounded-md text-xs font-semibold text-slate-700 focus:ring-2 focus:ring-slate-900 focus:outline-none transition" 
                                   value="0.00" <?= ($name === 'difference' || $name === 'final_dm' || $name === 'excess_charges') ? 'readonly tabindex="-1"' : '' ?>>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="flex justify-end items-center gap-3 pt-6 border-t border-slate-100">
                <button type="button" onclick="closeModal()" class="px-6 py-2.5 bg-slate-100 text-slate-700 rounded-xl text-xs font-bold hover:bg-slate-200 transition">CANCEL</button>
                <button type="submit" class="px-6 py-2.5 bg-slate-900 text-white rounded-xl text-xs font-bold hover:bg-slate-800 shadow-lg shadow-slate-900/10 transition">SAVE ITEM</button>
            </div>
        </form>
    </div>
</div>

<!-- UNIFIED EXPORT CHOICE MODAL -->
<div id="unifiedExportModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.4); backdrop-filter: blur(4px); z-index: 9999; justify-content: center; align-items: center;">
    <div style="background: #ffffff; padding: 30px; border-radius: 16px; width: 360px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1); text-align: center; position: relative; border: 1px solid #f1f5f9;">
        <button onclick="closeUnifiedExportModal()" style="position: absolute; top: 14px; right: 16px; background: #f8fafc; border: none; color: #64748b; width: 28px; height: 28px; border-radius: 50%; font-size: 16px; cursor: pointer; display: flex; items-center; justify-content: center;">&times;</button>
        <div style="width: 48px; height: 48px; background: #eff6ff; color: #3b82f6; border-radius: 12px; display: flex; align-items: center; justify-content: center; margin: 0 auto 16px auto; font-size: 20px;">
            <i class="las la-file-export"></i>
        </div>
        <h3 style="color: #0f172a; font-size: 16px; font-weight: 600; margin-bottom: 8px;">Export Options</h3>
        <p style="color: #64748b; font-size: 13px; margin-bottom: 24px;">Choose your preferred file format to continue.</p>
        <div style="display: flex; gap: 12px;">
            <button onclick="executeUnifiedExport('pdf')" style="flex: 1; background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; padding: 10px 16px; font-size: 13px; font-weight: 600; border-radius: 8px; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 6px;">
                <i class="las la-file-pdf" style="font-size: 16px;"></i> PDF
            </button>
            <button onclick="executeUnifiedExport('excel')" style="flex: 1; background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; padding: 10px 16px; font-size: 13px; font-weight: 600; border-radius: 8px; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 6px;">
                <i class="las la-file-excel" style="font-size: 16px;"></i> Excel
            </button>
        </div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- EMBEDDED EMAIL HUB MODALS (BULK REVIEW, PREVIEW, PROGRESS & LOADER)      -->
<!-- ========================================================================= -->

<!-- 1. BULK EMAIL REVIEW MODAL -->
<div id="bulkEmailReviewModal" style="display: none;" class="fixed inset-0 z-[99999] flex items-center justify-center bg-black/60 backdrop-blur-md">
    <div class="bg-white rounded-3xl shadow-2xl border border-gray-100 w-full max-w-6xl p-6 mx-4 flex flex-col max-h-[90vh]">
        <div class="flex justify-between items-start pb-4 border-b border-gray-100">
            <div>
                <h3 class="text-lg font-extrabold text-gray-900 tracking-tight flex items-center gap-2">
                    <i class="las la-envelope-open-text text-amber-600 text-xl"></i> Bulk Email Review & Validation
                </h3>
                <p id="bulkSummaryCount" class="text-xs text-gray-500 font-medium mt-0.5">0 accounts loaded for review</p>
            </div>
            <button type="button" onclick="closeBulkEmailReviewModal()" class="w-8 h-8 flex items-center justify-center rounded-full bg-gray-100 text-gray-400 hover:text-gray-700 hover:bg-gray-200 transition-all font-bold">✕</button>
        </div>

        <div class="py-3 px-4 my-3 bg-slate-50 border border-slate-200/80 rounded-2xl flex items-center justify-between gap-3">
            <div class="flex items-center gap-2 flex-wrap" id="statusCountersContainer">
                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-emerald-50 text-emerald-700 border border-emerald-200 rounded-lg text-xs font-bold shadow-xs">
                    <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span> Ready: <span id="countReady">0</span>
                </span>
                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-rose-50 text-rose-700 border border-rose-200 rounded-lg text-xs font-bold shadow-xs">
                    <span class="w-2 h-2 rounded-full bg-rose-500"></span> Missing Email: <span id="countMissingEmail">0</span>
                </span>
                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-amber-50 text-amber-700 border border-amber-200 rounded-lg text-xs font-bold shadow-xs">
                    <span class="w-2 h-2 rounded-full bg-amber-500"></span> Without SOA: <span id="countMissingSOA">0</span>
                </span>
                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-gray-100 text-gray-600 border border-gray-200 rounded-lg text-xs font-bold shadow-xs">
                    <span class="w-2 h-2 rounded-full bg-gray-400"></span> No Data: <span id="countNoData">0</span>
                </span>
            </div>
        </div>
        
        <div class="mb-3 px-4 py-3 bg-white border border-slate-200 rounded-2xl flex items-center gap-x-6 gap-y-2 flex-wrap">
            <span class="text-[10px] font-extrabold text-slate-500 uppercase tracking-wider">Send options</span>
            <label class="inline-flex items-center gap-2 text-xs font-semibold text-gray-700 cursor-pointer" title="Skip accounts with No Data or Missing Email">
                <input type="checkbox" id="optCompleteOnly" onchange="bulkOptChanged()" class="rounded border-gray-300 text-emerald-600">
                Only complete details (valid email + has data)
            </label>
            <label class="inline-flex items-center gap-2 text-xs font-semibold text-gray-700 cursor-pointer" title="Skip accounts that have no matching SOA">
                <input type="checkbox" id="optRequireSoa" onchange="bulkOptChanged()" class="rounded border-gray-300 text-emerald-600">
                Only with SOA
            </label>
            <label class="inline-flex items-center gap-2 text-xs font-semibold text-gray-700 cursor-pointer" title="Skip accounts whose excess charges are below ₱1.00 (₱0.00 to ₱0.99)">
                <input type="checkbox" id="optExcessOnly" onchange="bulkOptChanged()" class="rounded border-gray-300 text-emerald-600">
                Only with excess charges (skip below &#8369;1.00)
            </label>
            <span class="ml-auto inline-flex items-center gap-2 px-2.5 py-1 bg-slate-900 text-white rounded-lg text-xs font-bold">
                Will send: <span id="countWillSend">0</span> <span class="text-slate-400">|</span> Skipped: <span id="countWillSkip">0</span>
            </span>
        </div>
        <div class="border border-gray-200 rounded-2xl overflow-y-auto flex-grow max-h-[48vh] shadow-inner bg-white">
            <table class="w-full text-left border-collapse text-xs">
                <thead class="bg-slate-100/80 sticky top-0 z-10 text-slate-700 font-bold uppercase text-[10px] tracking-wider backdrop-blur-sm">
                    <tr>
                        <th class="p-3 text-center w-28 cursor-pointer hover:bg-slate-200/60 transition-colors select-none" onclick="sortBulkTable('status')">
                            Status <span id="sortIcon_status" class="text-amber-600 ml-0.5"></span>
                        </th>
                        <th class="p-3 cursor-pointer hover:bg-slate-200/60 transition-colors select-none" onclick="sortBulkTable('account')">
                            Account Number & Company <span id="sortIcon_account" class="text-amber-600 ml-0.5"></span>
                        </th>
                        <th class="p-3 cursor-pointer hover:bg-slate-200/60 transition-colors select-none" onclick="sortBulkTable('coverage')">
                            Coverage Dates <span id="sortIcon_coverage" class="text-amber-600 ml-0.5"></span>
                        </th>
                        <th class="p-3">Recipient Email</th>
                        <th class="p-3">CC Emails</th>
                        <th class="p-3 text-center w-24">Preview</th>
                    </tr>
                </thead>
                <tbody id="bulkReviewTableBody" class="divide-y divide-gray-100"></tbody>
            </table>
        </div>

        <div class="flex justify-end gap-3 mt-4 pt-3 border-t border-gray-100">
            <button type="button" onclick="closeBulkEmailReviewModal()" class="px-5 py-2.5 bg-gray-100 text-gray-700 rounded-xl text-xs font-bold hover:bg-gray-200 transition-all">Cancel</button>
            <button type="button" onclick="proceedBulkDispatchFromModal()" class="px-6 py-2.5 bg-emerald-600 text-white rounded-xl text-xs font-bold hover:bg-emerald-700 shadow-lg shadow-emerald-600/20 transition-all flex items-center gap-2">
                <i class="las la-paper-plane text-sm"></i> Confirm & Send Emails
            </button>
        </div>
    </div>
</div>

<!-- 2. SINGLE EMAIL PREVIEW MODAL -->
<div id="emailPreviewModal" style="display: none;" class="fixed inset-0 z-[99999] flex items-center justify-center bg-black/60 backdrop-blur-sm">
    <div class="bg-white rounded-3xl shadow-2xl border border-gray-100 w-full max-w-3xl p-6 mx-4 max-h-[90vh] flex flex-col">
        <div class="flex justify-between items-center mb-4 pb-2 border-b">
            <h3 class="text-base font-bold text-gray-800">Email Preview & Customization</h3>
            <button type="button" onclick="closeEmailPreviewModal()" class="text-gray-400 hover:text-gray-600 font-bold">✕</button>
        </div>

        <form id="emailPreviewForm" class="flex flex-col flex-grow overflow-y-auto space-y-3" enctype="multipart/form-data">
            <input type="hidden" id="preview_dm_id" name="dm_ids" value="">
            <input type="hidden" id="preview_item_ids" name="item_ids" value="">
            <input type="hidden" id="preview_start_date" name="start_date" value="">
            <input type="hidden" id="preview_end_date" name="end_date" value="">
            
            <div>
                <label class="block text-[10px] font-bold text-gray-500 uppercase">To Email</label>
                <input type="email" id="preview_to" name="recipient_email" class="w-full p-2 border rounded-xl text-xs bg-gray-50" required>
            </div>

            <div>
                <label class="block text-[10px] font-bold text-gray-500 uppercase">CC Emails (Comma-separated)</label>
                <input type="text" id="preview_cc" name="cc_emails" class="w-full p-2 border rounded-xl text-xs bg-gray-50" placeholder="e.g. accounting@company.com">
            </div>

            <div>
                <label class="block text-[10px] font-bold text-gray-500 uppercase">Subject</label>
                <input type="text" id="preview_subject" name="subject" class="w-full p-2 border rounded-xl text-xs bg-gray-50" required>
            </div>

            <div class="flex flex-col flex-grow">
                <div class="flex justify-between items-center mb-1">
                    <label class="block text-[10px] font-bold text-gray-500 uppercase">Message Body</label>
                    <div class="flex gap-1 bg-gray-100 p-1 rounded-lg">
                        <button type="button" onclick="switchPreviewMode('visual')" id="btnVisualTab" class="px-3 py-1 bg-white shadow-xs text-xs font-bold text-blue-600 rounded-md transition-all">Visual Preview</button>
                        <button type="button" onclick="switchPreviewMode('code')" id="btnCodeTab" class="px-3 py-1 text-xs font-bold text-gray-600 rounded-md transition-all">HTML Code</button>
                    </div>
                </div>

                <div id="visualPreviewContainer" class="w-full p-4 border rounded-xl bg-white shadow-inner overflow-y-auto max-h-72"></div>
                <textarea id="preview_body" name="html_content" rows="8" oninput="syncVisualPreviewFromCode()" class="w-full p-3 border rounded-xl text-xs bg-gray-50 font-mono hidden" required></textarea>
            </div>

            <div>
                <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Attachments to Include</label>
                <div id="preview_attachments_container" class="p-2 border rounded-xl bg-gray-50 text-xs space-y-1 max-h-24 overflow-y-auto"></div>
                <div class="mt-2 pt-2 border-t border-gray-200">
                    <label class="block text-[9px] font-bold text-emerald-600 uppercase mb-1">+ Upload New File (Optional)</label>
                    <input type="file" name="additional_attachments[]" id="additional_attachments" multiple class="w-full p-1 border rounded-lg text-xs bg-white text-gray-600 file:mr-2 file:py-1 file:px-2 file:rounded-md file:border-0 file:text-[10px] file:font-semibold file:bg-emerald-50 file:text-emerald-700 hover:file:bg-emerald-100">
                </div>
            </div>

            <div class="flex justify-end gap-2 pt-3 border-t">
                <button type="button" onclick="closeEmailPreviewModal()" class="px-4 py-2 bg-gray-200 text-gray-700 rounded-xl text-xs font-bold hover:bg-gray-300">Cancel</button>
                <button type="button" onclick="submitConfirmedEmail()" class="px-5 py-2 bg-emerald-600 text-white rounded-xl text-xs font-bold hover:bg-emerald-700 shadow-md">Send Email Now</button>
            </div>
        </form>
    </div>
</div>

<!-- 3. DISPATCH PROGRESS TERMINAL MODAL -->
<div id="dispatchProgressModal" style="display: none;" class="fixed inset-0 z-[99999] flex items-center justify-center bg-black/60 backdrop-blur-md p-4">
    <div class="bg-white rounded-3xl shadow-2xl border border-gray-100 w-full max-w-4xl p-6 md:p-8 mx-4 flex flex-col max-h-[85vh] overflow-hidden">
        <div class="flex items-center justify-between pb-4 border-b border-gray-100 mb-4 shrink-0">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-2xl bg-amber-50 border border-amber-100 flex items-center justify-center shadow-sm">
                    <i class="las la-paper-plane text-amber-600 text-xl animate-pulse"></i>
                </div>
                <div>
                    <h3 class="text-base font-extrabold text-gray-900 tracking-tight">Dispatching Statement Emails</h3>
                    <p class="text-[11px] text-gray-500 font-medium">Processing records in secure batches...</p>
                </div>
            </div>
            <span id="batchProgressCounter" class="text-xs font-bold text-amber-700 bg-amber-50 border border-amber-200 px-3 py-1.5 rounded-xl shadow-xs">Batch 0/0</span>
        </div>
    
        <div class="overflow-y-auto flex-grow space-y-4 pr-1">
            <div class="bg-slate-50/80 border border-slate-200/80 p-4 rounded-2xl">
                <div class="flex justify-between items-center mb-2">
                    <span id="dispatchProgressText" class="text-sm md:text-base font-extrabold text-slate-900">Initializing dispatch process...</span>                
                    <span id="dispatchProgressPercent" class="text-xs font-extrabold text-emerald-600 bg-emerald-50 px-2 py-0.5 rounded-md border border-emerald-200">0%</span>
                </div>
                <div class="w-full bg-slate-200 rounded-full h-3.5 overflow-hidden p-0.5 border border-slate-300 shadow-inner">
                    <div id="dispatchProgressBar" class="bg-gradient-to-r from-emerald-500 to-teal-500 h-2.5 rounded-full transition-all duration-400 shadow-sm" style="width: 0%"></div>
                </div>
            </div>

            <div class="flex flex-col min-h-[260px] max-h-[320px] bg-slate-950 text-slate-200 text-xs font-mono p-4 rounded-2xl shadow-inner border border-slate-800 overflow-hidden">
                <div class="flex items-center justify-between pb-2 mb-2 border-b border-slate-800/80 text-[11px] text-slate-400 uppercase tracking-wider font-bold shrink-0">
                    <span>Live Terminal Activity Log</span>
                    <span class="flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-emerald-500 animate-ping"></span> Live</span>
                </div>
                <div id="dispatchProgressLog" class="flex-grow overflow-y-auto space-y-1.5 pr-2 custom-scrollbar">
                    <div class="text-slate-500 italic">Waiting for batch dispatch to start...</div>
                </div>
            </div>
        </div>

        <div class="flex justify-end pt-4 mt-4 border-t border-gray-100 shrink-0">
            <button type="button" id="closeDispatchModalBtn" onclick="closeDispatchModal()" style="display:none;" class="px-6 py-2.5 bg-slate-900 text-white rounded-xl text-xs font-bold hover:bg-slate-800 shadow-lg shadow-slate-900/20 transition-all flex items-center gap-2">
                <i class="las la-check-circle text-base"></i> Close & Reload Page
            </button>
        </div>
    </div>
</div>

<!-- 4. FULL-PAGE LOADER OVERLAY (showLoader / hideLoader) -->
<div id="pageLoaderOverlay" style="display: none;" class="app-loader" role="status" aria-live="polite">
    <div class="app-loader-card">
        <div class="app-loader-ring"></div>
        <p id="pageLoaderText" class="app-loader-text">Loading, please wait...</p>
        <p class="app-loader-sub">Please don't close or refresh this page.</p>
        <div class="app-loader-bar"><span></span></div>
    </div>
</div>

<!-- 5. EMAIL HUB INPUT MODAL (PASTE / CSV) -->
<div id="emailHubInputModal" style="display: none;" class="fixed inset-0 z-[99999] flex items-center justify-center bg-black/60 backdrop-blur-md">
    <div class="bg-white rounded-3xl shadow-2xl border border-gray-100 w-full max-w-2xl p-6 mx-4 flex flex-col">
        
        <div class="flex justify-between items-center mb-4 pb-3 border-b border-gray-100">
            <div>
                <h3 class="text-base font-bold text-gray-800 uppercase tracking-wider">Email Hub</h3>
                <p class="text-[11px] text-gray-500">Manage bulk emailing via pasted accounts or CSV upload.</p>
            </div>
            <button type="button" onclick="closeEmailHubModal()" class="w-8 h-8 flex items-center justify-center rounded-full bg-gray-100 text-gray-400 hover:text-gray-700 hover:bg-gray-200 transition-all font-bold">✕</button>
        </div>

        <div class="flex border-b border-gray-200 mb-4">
            <button type="button" onclick="switchEmailHubTab(1)" id="tabBtn1" class="flex-1 pb-2 text-xs font-bold text-amber-600 border-b-2 border-amber-600 transition-all uppercase tracking-wider">
                Paste Accounts / Emails
            </button>
            <button type="button" onclick="switchEmailHubTab(2)" id="tabBtn2" class="flex-1 pb-2 text-xs font-bold text-gray-400 border-b-2 border-transparent hover:text-gray-600 transition-all uppercase tracking-wider">
                Upload CSV
            </button>
        </div>

        <!-- TAB 1: PASTE -->
        <div id="emailHubTab1" class="space-y-3">
            <div>
                <div class="flex justify-between items-center mb-1">
                    <label class="block text-[11px] font-bold text-gray-600 uppercase">Accounts or Email List</label>
                    <span id="pasteItemCount" class="text-xs font-semibold text-blue-600">0 items found</span>
                </div>
                <textarea id="pasteAccountInput" rows="6" oninput="updateEmailHubPasteCount()" class="w-full p-3 border border-gray-200 rounded-xl text-xs focus:ring-2 focus:ring-amber-500 focus:outline-none resize-none bg-gray-50 font-mono" placeholder="Paste account numbers per line..."></textarea>
            </div>

            <div class="grid grid-cols-2 gap-3 p-3 bg-gray-50 rounded-xl border border-gray-200">
                <div>
                    <label class="block text-[10px] font-bold text-gray-600 uppercase mb-1">Start Date (Optional)</label>
                    <input type="date" id="hubStartDate" class="w-full p-2 border border-gray-200 rounded-lg text-xs bg-white text-gray-700 focus:outline-none focus:ring-2 focus:ring-amber-500 shadow-sm">
                </div>
                <div>
                    <label class="block text-[10px] font-bold text-gray-600 uppercase mb-1">End Date (Optional)</label>
                    <input type="date" id="hubEndDate" class="w-full p-2 border border-gray-200 rounded-lg text-xs bg-white text-gray-700 focus:outline-none focus:ring-2 focus:ring-amber-500 shadow-sm">
                </div>
            </div>

            <button type="button" onclick="processPasteEmailHub()" class="w-full py-2.5 bg-[#1e293b] text-white rounded-xl text-xs font-bold hover:bg-[#0f172a] shadow-md transition-all mt-2 flex items-center justify-center gap-2">
                <i class="las la-paper-plane text-sm"></i> Process and Review Emails
            </button>
        </div>

        <!-- TAB 2: CSV UPLOAD -->
        <div id="emailHubTab2" class="space-y-3" style="display: none;">
            <div class="p-6 border-2 border-dashed border-gray-300 rounded-2xl bg-gray-50 text-center flex flex-col items-center justify-center py-6">
                <i class="las la-cloud-upload-alt text-4xl text-amber-600 mb-2"></i>
                <h4 class="font-bold text-xs text-gray-700 mb-1 uppercase">Upload CSV File</h4>
                <p class="text-[11px] text-gray-500 mb-3">Drag your CSV file here or click to browse.</p>
                <input type="file" id="csvEmailFile" accept=".csv" class="hidden" onchange="handleCsvFileSelect(this)">
                <button type="button" onclick="document.getElementById('csvEmailFile').click()" class="px-4 py-2 bg-white border border-gray-300 text-gray-700 rounded-xl text-xs font-semibold hover:bg-gray-100 shadow-sm">
                    Browse File
                </button>
                <span id="selectedCsvFileName" class="text-xs text-emerald-600 font-medium mt-2"></span>
            </div>

            <div class="flex items-center justify-between p-3 bg-amber-50 border border-amber-200 rounded-xl">
                <div>
                    <h5 class="text-xs font-bold text-amber-900">Need a template?</h5>
                    <p class="text-[10px] text-amber-700">Download the CSV template format.</p>
                </div>
                <button type="button" onclick="downloadEmailCsvTemplate()" class="px-3 py-1.5 bg-amber-600 text-white rounded-xl text-xs font-bold hover:bg-amber-700 shadow-sm whitespace-nowrap">
                    Download Template
                </button>
            </div>

            <button type="button" onclick="processCsvEmailHub()" class="w-full py-2.5 bg-[#1e293b] text-white rounded-xl text-xs font-bold hover:bg-[#0f172a] shadow-md transition-all mt-2 flex items-center justify-center gap-2">
                <i class="las la-upload text-sm"></i> Upload and Process CSV
            </button>
        </div>

    </div>
</div>

<script>
let currentExportContext = ''; 
let activeDmId = 0; 
let hasChanges = false;
let downloadTimer;
let bulkAccountsCache = [];

// -------------------------------------------------------------------------
// EXPORT AND BREAKDOWN HANDLERS
// -------------------------------------------------------------------------
function bulkExportPDF() {
    let checkboxes = document.querySelectorAll('.dm-checkbox:checked');
    if (checkboxes.length === 0) return alert("Please select at least one account.");
    currentExportContext = 'bulk';
    document.getElementById('unifiedExportModal').style.display = 'flex';
}

function updateCount() {
    const textarea = document.getElementById('exportPasteArea');
    const countSpan = document.getElementById('accountCount');
    if (!textarea || !countSpan) return;

    const rawText = textarea.value;
    const lines = rawText.split('\n');
    const validAccounts = new Set();

    lines.forEach(line => {
        const trimmed = line.trim();
        if (trimmed !== '') {
            const parts = trimmed.split(/\s+/);
            const token = parts[0];
            if (/^\d{5,15}$/.test(token)) {
                validAccounts.add(token);
            }
        }
    });

    const count = validAccounts.size;
    countSpan.innerText = `${count} item${count === 1 ? '' : 's'} found`;
}

function processExportPaste() {
    const rawData = document.getElementById('exportPasteArea').value;
    if (!rawData.trim()) return alert("No data pasted to export.");
    currentExportContext = 'paste';
    document.getElementById('unifiedExportModal').style.display = 'flex';
}

function exportSelectedItems() {
    const checkedBoxes = document.querySelectorAll('.item-checkbox:checked');
    if (checkedBoxes.length === 0) return alert("Please select at least one record to export.");
    currentExportContext = 'breakdown_selected';
    document.getElementById('unifiedExportModal').style.display = 'flex';
}

function exportBreakdown() {
    if (activeDmId > 0) {
        currentExportContext = 'breakdown_single';
        document.getElementById('unifiedExportModal').style.display = 'flex';
    } else {
        alert("Error: No account selected.");
    }
}

function openPasteExportModal() {
    const pasteArea = document.getElementById('exportPasteArea');
    const startDate = document.getElementById('exportStartDate');
    const endDate = document.getElementById('exportEndDate');
    const countSpan = document.getElementById('accountCount');

    if (pasteArea) pasteArea.value = '';
    if (startDate) startDate.value = '';
    if (endDate) endDate.value = '';
    if (countSpan) countSpan.innerText = '0 items found';

    document.getElementById('pasteExportModal').classList.remove('hidden');
}

function closePasteModal() {
    document.getElementById('pasteExportModal').classList.add('hidden');
    const pasteArea = document.getElementById('exportPasteArea');
    const startDate = document.getElementById('exportStartDate');
    const endDate = document.getElementById('exportEndDate');
    const countSpan = document.getElementById('accountCount');

    if (pasteArea) pasteArea.value = '';
    if (startDate) startDate.value = '';
    if (endDate) endDate.value = '';
    if (countSpan) countSpan.innerText = '0 items found';
}

function closeUnifiedExportModal() {
    document.getElementById('unifiedExportModal').style.display = 'none';
}

function executeUnifiedExport(format) {
    closeUnifiedExportModal();
    let startDate = document.querySelector('input[name="start_date"]') ? document.querySelector('input[name="start_date"]').value : '';
    let endDate = document.querySelector('input[name="end_date"]') ? document.querySelector('input[name="end_date"]').value : '';

    if (currentExportContext === 'bulk') {
        let checkboxes = document.querySelectorAll('.dm-checkbox:checked');
        let ids = Array.from(checkboxes).map(cb => cb.value);
        let target = 'export_bulk_pdf.php';
        window.location.href = target + '?type=' + format + '&ids=' + ids.join(',') + '&start_date=' + startDate + '&end_date=' + endDate;

    } else if (currentExportContext === 'paste') {
        let formData = new FormData();
        formData.append('accounts', document.getElementById('exportPasteArea').value);
        formData.append('startDate', document.getElementById('exportStartDate').value);
        formData.append('endDate', document.getElementById('exportEndDate').value);
        
        let target = (format === 'excel') ? 'export_paste_excel.php' : 'export_paste.php';
        fetch(target, { method: 'POST', body: formData })
        .then(res => res.blob())
        .then(blob => {
            let url = window.URL.createObjectURL(blob);
            let a = document.createElement('a');
            a.href = url;
            a.download = "Export_" + new Date().getTime() + ".zip";
            a.click();
        })
        .catch(() => alert('Export failed. Please try again.'))
        .finally(hideLoader);

    } else if (currentExportContext === 'breakdown_selected' || currentExportContext === 'breakdown_single') {
        let ids = [];
        if (currentExportContext === 'breakdown_selected') {
            ids = Array.from(document.querySelectorAll('.item-checkbox:checked')).map(cb => cb.value);
        }
        let target = 'export_breakdown_pdf.php';
        window.location.href = target + '?type=' + format + '&dm_id=' + activeDmId + (ids.length ? '&item_ids=' + ids.join(',') : '') + '&start_date=' + startDate + '&end_date=' + endDate + '&period=' + activeBreakdownPeriod;
    }
}

function openBreakdownModal(event, dm_id, accountNum, company, assignee) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    hasChanges = false;
    activeDmId = dm_id; 
    
    const modal = document.getElementById('breakdownModal');
    if (modal) {
        modal.classList.remove('hidden');
    }

    // Only overwrite the header when called with real values (re-loads after delete pass blanks)
    if (accountNum) {
        document.getElementById('modalAccountNumber').innerText = "Account Number: " + accountNum;
        document.getElementById('modalCompany').innerText = "Company: " + company;
    }

    // Fresh open -> auto-select the tab that has data (2026 & forward first; falls back to 2025 & backward
    // when only older data exists). A re-load (event === null) keeps the current tab.
    if (event) {
        bdShowLoading();
        pickInitialBreakdownTab();
    } else {
        setBreakdownTab(activeBreakdownPeriod);
    }
}

function breakdownDateRange() {
    const startDateInput = document.querySelector('input[name="start_date"]');
    const endDateInput = document.querySelector('input[name="end_date"]');
    return {
        start: startDateInput ? startDateInput.value : '',
        end: endDateInput ? endDateInput.value : ''
    };
}

// Row counts per tab -> shown on the tab buttons; resolves with {new, legacy}
function fetchBreakdownCounts() {
    const r = breakdownDateRange();
    return fetch('get_breakdown.php?counts=1&dm_id=' + activeDmId +
                 '&start=' + encodeURIComponent(r.start) + '&end=' + encodeURIComponent(r.end))
        .then(res => res.json())
        .then(c => {
            const n = document.getElementById('cntBreakdownNew');
            const l = document.getElementById('cntBreakdownLegacy');
            if (n) n.textContent = c.new;
            if (l) l.textContent = c.legacy;
            return c;
        });
}

// ---- Loading helpers: one themed overlay for every slow action ----
let loaderFailsafe = null;
function showLoader(msg, maxMs) {
    const ov = document.getElementById('pageLoaderOverlay');
    if (!ov) return;
    const t = document.getElementById('pageLoaderText');
    if (t) t.textContent = msg || 'Loading, please wait...';
    ov.style.display = 'flex';
    clearTimeout(loaderFailsafe);
    loaderFailsafe = setTimeout(hideLoader, maxMs || 120000);   // never leave the user stuck behind the overlay
}
function hideLoader() {
    const ov = document.getElementById('pageLoaderOverlay');
    if (ov) ov.style.display = 'none';
    clearTimeout(loaderFailsafe);
}
function dmGo(url) { showLoader('Loading records...'); window.location.href = url; }
function dmSubmit(form) { showLoader('Loading records...'); form.submit(); }

// Page navigation (search, filters, sort, paging, reset): show the loader while the next page loads
document.addEventListener('submit', function (e) {
    const f = e.target;
    if (e.defaultPrevented || !f || f.target === '_blank') return;
    if ((f.getAttribute('method') || 'get').toLowerCase() === 'get') showLoader('Loading records...');
});
document.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey) return;
    const a = e.target.closest ? e.target.closest('a[href]') : null;
    if (!a || a.target === '_blank' || a.hasAttribute('download')) return;
    if (/^(\?|list_dm\.php)/.test(a.getAttribute('href') || '')) showLoader('Loading records...');
});
window.addEventListener('pageshow', hideLoader);   // coming back with the browser Back button

// Breakdown table: spinner row while loading, retry row on failure
function bdShowLoading(msg) {
    const body = document.getElementById('modalContentBody');
    if (body) body.innerHTML = '<tr><td colspan="30" class="bd-loading"><span class="bd-spin"></span><span>' + (msg || 'Loading records...') + '</span></td></tr>';
    const box = document.getElementById('bdSearch');
    if (box) box.value = '';
    const showing = document.getElementById('bdShowing');
    if (showing) showing.textContent = 'Loading records...';
    const pager = document.getElementById('bdPager');
    if (pager) pager.innerHTML = '';
}
function bdShowError() {
    const body = document.getElementById('modalContentBody');
    if (body) body.innerHTML = '<tr><td colspan="30" class="bd-loading bd-error">Could not load the records. <button type="button" class="bd-retry" onclick="setBreakdownTab(activeBreakdownPeriod)">Retry</button></td></tr>';
    const showing = document.getElementById('bdShowing');
    if (showing) showing.textContent = 'Failed to load records';
}

// ---- Breakdown: client-side search + paging (10 rows per page) ----
let bdPage = 1;
const BD_PAGE_SIZE = 10;

function bdRows() {
    return Array.from(document.querySelectorAll('#modalContentBody tr')).filter(tr => tr.querySelector('.item-checkbox'));
}
function bdSearchChanged() { bdPage = 1; bdRefresh(); }
function bdGo(p) { bdPage = p; bdRefresh(); }

function bdRefresh(resetPage) {
    if (resetPage) bdPage = 1;
    const box = document.getElementById('bdSearch');
    const q = box ? box.value.trim().toLowerCase() : '';
    const rows = bdRows();
    const matched = rows.filter(tr => q === '' || tr.textContent.toLowerCase().indexOf(q) !== -1);
    const total = matched.length;
    const pages = Math.max(1, Math.ceil(total / BD_PAGE_SIZE));
    if (bdPage > pages) bdPage = pages;
    if (bdPage < 1) bdPage = 1;
    const from = (bdPage - 1) * BD_PAGE_SIZE;
    const to = from + BD_PAGE_SIZE;

    rows.forEach(tr => { tr.style.display = 'none'; });
    matched.forEach((tr, i) => { if (i >= from && i < to) tr.style.display = ''; });

    const showing = document.getElementById('bdShowing');
    if (showing) {
        showing.textContent = total === 0
            ? (rows.length ? 'No matching records' : 'Showing 0 records')
            : 'Showing ' + (from + 1) + '\u2013' + Math.min(to, total) + ' of ' + total + ' records';
    }

    const pager = document.getElementById('bdPager');
    if (!pager) return;
    if (total <= BD_PAGE_SIZE) { pager.innerHTML = ''; return; }
    let start = Math.max(1, bdPage - 2);
    let end = Math.min(pages, start + 4);
    start = Math.max(1, end - 4);
    let h = '<button type="button" class="bd-pg" ' + (bdPage === 1 ? 'disabled' : '') + ' onclick="bdGo(' + (bdPage - 1) + ')"><i class="las la-angle-left"></i></button>';
    for (let i = start; i <= end; i++) {
        h += '<button type="button" class="bd-pg' + (i === bdPage ? ' active' : '') + '" onclick="bdGo(' + i + ')">' + i + '</button>';
    }
    h += '<button type="button" class="bd-pg" ' + (bdPage === pages ? 'disabled' : '') + ' onclick="bdGo(' + (bdPage + 1) + ')"><i class="las la-angle-right"></i></button>';
    pager.innerHTML = h;
}

function pickInitialBreakdownTab() {
    fetchBreakdownCounts()
        .then(c => setBreakdownTab((c.new === 0 && c.legacy > 0) ? 'legacy' : 'new', true))
        .catch(() => setBreakdownTab('new'));
}

// ---- Breakdown tabs: 'new' = 2026 & forward (new template), 'legacy' = 2025 & backward ----
let activeBreakdownPeriod = 'new';

function setBreakdownTab(period, skipCounts) {
    activeBreakdownPeriod = (period === 'legacy') ? 'legacy' : 'new';
    const isLegacy = activeBreakdownPeriod === 'legacy';

    const tabNew = document.getElementById('tabBreakdownNew');
    const tabOld = document.getElementById('tabBreakdownLegacy');
    if (tabNew && tabOld) {
        tabNew.classList.toggle('active', !isLegacy);
        tabOld.classList.toggle('active', isLegacy);
    }

    document.getElementById('theadNew').classList.toggle('hidden', isLegacy);
    document.getElementById('theadLegacy').classList.toggle('hidden', !isLegacy);
    document.querySelectorAll('.modal-select-all').forEach(chk => { chk.checked = false; });

    bdShowLoading();

    if (!skipCounts) { fetchBreakdownCounts().catch(() => {}); }

    const startDateInput = document.querySelector('input[name="start_date"]');
    const endDateInput = document.querySelector('input[name="end_date"]');
    const startDate = startDateInput ? startDateInput.value : '';
    const endDate = endDateInput ? endDateInput.value : '';

    fetch('get_breakdown.php?dm_id=' + activeDmId + '&period=' + activeBreakdownPeriod +
          '&start=' + encodeURIComponent(startDate) + '&end=' + encodeURIComponent(endDate))
    .then(response => response.text())
    .then(html => {
        document.getElementById('modalContentBody').innerHTML = html;
        bdRefresh(true);
    })
    .catch(err => {
        console.error("Fetch error:", err);
        bdShowError();
    });
}

function toggleModalCheckboxes(source) {
    // Only the rows currently shown (search / page) - hidden rows are never selected by "select all"
    document.querySelectorAll('#modalContentBody tr').forEach(tr => {
        if (tr.style.display === 'none') return;
        const cb = tr.querySelector('.item-checkbox');
        if (cb) cb.checked = source.checked;
    });
}

function toggleSelectAll(source) {
    document.querySelectorAll('.dm-checkbox').forEach(cb => cb.checked = source.checked);
}

function deleteBreakdownItem(item_id) {
    if (!confirm("Are you sure you want to delete this record?")) return;
    
    fetch('delete_breakdown_item.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'item_id=' + item_id
    }).then(() => {
        openBreakdownModal(null, activeDmId, '', '', '');
    });
}

function deleteSelectedItems() {
    const modalBody = document.getElementById('modalContentBody');
    const checkedBoxes = modalBody.querySelectorAll('.item-checkbox:checked');
    const accountNum = document.getElementById('modalAccountNumber').innerText;
    
    if (checkedBoxes.length === 0) {
        alert("Please select at least one record to delete.");
        return;
    }
    
    if (!confirm("Are you sure you want to delete these records?")) return;

    const ids = Array.from(checkedBoxes).map(cb => cb.value);

    showLoader('Deleting records...');
    fetch('delete_bulk_dm.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'item_ids=' + ids.join(',') + '&dm_id=' + activeDmId
    })
    .then(response => response.text())
    .then(rawText => {
        let data;
        try {
            data = JSON.parse(rawText);
        } catch (e) {
            console.error("Invalid JSON response:", rawText);
            alert("Server Error: Response is not valid JSON.");
            return;
        }

        if (data.status === 'success') {
            if (data.account_deleted) {
                alert("Notification: Account " + accountNum + " has been removed.");
                window.location.reload(); 
            } else {
                const totalDisplay = document.getElementById('totalDebitMemoDisplay');
                if(totalDisplay) {
                    totalDisplay.innerText = '₱' + data.new_total;
                }
                checkedBoxes.forEach(cb => cb.closest('tr').remove());
                bdRefresh();
                fetchBreakdownCounts().catch(() => {});
            }
        } else {
            alert('Error: ' + data.message);
        }
    })
    .catch(error => console.error('Fetch Error:', error))
    .finally(hideLoader);
}

function closeBreakdownModal(event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    const modal = document.getElementById('breakdownModal');
    if (modal) {
        modal.classList.add('hidden');
    }
    if (hasChanges) {
        window.location.reload();
    }
}

function closeModal() {
    document.getElementById('addEditModal').classList.add('hidden');
}

function fetchAccountDetails(accNum) {
    if (!accNum) return;
    const feedback = document.getElementById('accFeedback');
    feedback.innerText = "Searching...";
    feedback.className = "text-[9px] font-bold text-blue-500 mt-1";

    fetch('list_dm.php?account_number=' + encodeURIComponent(accNum))
    .then(response => response.json())
    .then(data => {
        const form = document.getElementById('addEditForm');
        if (data && data.company) {
            form.querySelector('input[name="company"]').value = data.company;
            form.querySelector('input[name="assignee"]').value = data.assignee_name;
            form.querySelector('input[name="mobile_number"]').value = data.mobile_number;
            form.querySelector('input[name="carrier"]').value = data.carrier_name;
            
            feedback.innerText = "✓ Found";
            feedback.className = "text-[9px] font-bold text-green-600 mt-1";
        } else {
            form.querySelector('input[name="company"]').value = '';
            form.querySelector('input[name="assignee"]').value = '';
            form.querySelector('input[name="mobile_number"]').value = '';
            form.querySelector('input[name="carrier"]').value = '';
            
            feedback.innerText = "⚠ New Account - Please enter details";
            feedback.className = "text-[9px] font-bold text-amber-600 mt-1";
        }
    });
}

document.addEventListener('focusin', function(e) {
    if (e.target.tagName === 'INPUT' && e.target.type === 'number') {
        if (e.target.value === '0.00') {
            e.target.value = '';
        }
    }
});

document.addEventListener('focusout', function(e) {
    if (e.target.tagName === 'INPUT' && e.target.type === 'number') {
        if (e.target.value === '' || e.target.value === null) {
            e.target.value = '0.00';
        }
    }
});

function loadBreakdown(dm_id) {
    activeDmId = dm_id;
    const timestamp = new Date().getTime();
    bdShowLoading();
    fetch('get_breakdown.php?dm_id=' + dm_id + '&period=' + activeBreakdownPeriod + '&t=' + timestamp)
    .then(response => response.text())
    .then(html => {
        document.getElementById('modalContentBody').innerHTML = html;
        document.getElementById('breakdownModal').classList.remove('hidden');
        bdRefresh();
    })
    .catch(err => {
        console.error("Fetch error:", err);
        bdShowError();
    });
}

document.getElementById('addEditForm').addEventListener('submit', function(e) {
    e.preventDefault(); 
    const submitBtn = this.querySelector('button[type="submit"]');
    const originalText = submitBtn.innerText;
    
    const requiredFields = ['account_number', 'company', 'mobile_number', 'carrier', 'coverage_start', 'coverage_end'];
    let allFieldsFilled = true;

    requiredFields.forEach(fieldName => {
        const input = this.querySelector(`input[name="${fieldName}"]`);
        if (!input || input.value.trim() === '') {
            allFieldsFilled = false;
        }
    });

    if (!allFieldsFilled) {
        alert("Validation Error: Please fill in all required fields.");
        return;
    }

    const amountInputs = this.querySelectorAll('input[type="number"]');
    let hasAmount = false;
    amountInputs.forEach(input => {
        if (parseFloat(input.value) > 0) {
            hasAmount = true;
        }
    });

    if (!hasAmount) {
        alert("Validation Error: Please enter at least one amount value greater than zero.");
        return;
    }

    submitBtn.innerText = "SAVING...";
    submitBtn.disabled = true;
    showLoader('Saving record...');

    const formElement = this;

    fetch('save_record.php', {
        method: 'POST',
        body: new FormData(formElement)
    })
    .then(response => response.json())
    .then(data => {
        submitBtn.innerText = originalText;
        submitBtn.disabled = false;
        hideLoader();

        if (data.status === 'success') {
            closeModal();
            formElement.reset();
            const formDmIdInput = document.getElementById('form_dm_id');
            if (formDmIdInput) {
                formDmIdInput.value = '';
            }

            if (typeof activeDmId !== 'undefined' && activeDmId > 0) {
                loadBreakdown(activeDmId);
            } else {
                showLoader('Refreshing list...');
                window.location.reload();
            }
        } else {
            alert("Error: " + data.message);
        }
    })
    .catch(err => {
        console.error("Submission Error:", err);
        alert("An unexpected error occurred.");
        submitBtn.innerText = originalText;
        submitBtn.disabled = false;
        hideLoader();
    });
});

function openAddEditModal(dm_id = '') {
    const form = document.getElementById('addEditForm');
    form.reset();
    hasChanges = true;
    const accInput = form.querySelector('input[name="account_number"]');
    accInput.readOnly = false;
    accInput.value = '';

    document.getElementById('modalFormTitle').innerText = "Add Debit Memo Item";
    document.getElementById('form_dm_id').value = dm_id;
    document.getElementById('addEditModal').classList.remove('hidden');
    calculateEditModalValues();
}

function editBreakdownItem(itemId) {
    hasChanges = true;
    showLoader('Loading record...', 20000);
    fetch('get_item_data.php?id=' + itemId)
    .then(res => { hideLoader(); return res.text(); }, err => { hideLoader(); alert('Could not load the record. Please try again.'); throw err; })
    .then(text => {
        let data;
        try {
            data = JSON.parse(text);
        } catch (e) {
            console.error("Server returned invalid JSON:", text);
            alert("Error: get_item_data.php did not return valid JSON.");
            return;
        }

        if (!data) return;

        const form = document.getElementById('addEditForm');
        const accInput = form.querySelector('input[name="account_number"]');
        accInput.readOnly = false;

        const mappings = {
            'account_number': data.account_number,
            'company': data.company,
            'assignee': data.assignee_name,
            'mobile_number': data.mobile_number,
            'carrier': data.carrier_name,
            'coverage_start': data.coverage_start,
            'coverage_end': data.coverage_end,
            'approve_plan': data.approved_plan,
            'phone_amort': data.phone_amortization,
            'debit_adj': data.debit_adj,
            'credit_adj': data.credit_adj,
            'other_charges': data.other_charges,
            'local': data.local_call_text,
            'ndd': data.ndd_charges,
            'idd': data.idd_charges,
            'roam': data.roaming_charges,
            'sms': data.sms_charges,
            'gprs': data.gprs_charges,
            'wiz_usage': data.wiz_usage,
            'loading': data.loading_charges,
            'vat': data.vat,
            'oct': data.oct,
            'current_charges': data.current_charges,
            'total_amount_due': data.total_amount_due,
            'debit_memo_details': data.debit_memo_details,
            'system_generated_dm': data.system_generated_dm,
            'add_ons': data.add_ons,          
            'final_dm': data.final_dm         
        };

        for (const [name, value] of Object.entries(mappings)) {
            const input = form.querySelector(`input[name="${name}"]`);
            if (input) {
                input.value = value !== null ? value : '';
            }
        }

        document.getElementById('form_dm_id').value = data.id;
        document.getElementById('modalFormTitle').innerText = "Edit Debit Memo Item";
        accInput.readOnly = true;

        document.getElementById('addEditModal').classList.remove('hidden');
        calculateEditModalValues();
    })
    .catch(err => console.error("Fetch Error:", err));
}

function deleteSelected() {
    const checkboxes = document.querySelectorAll('.dm-checkbox:checked');
    const ids = Array.from(checkboxes).map(cb => cb.value);

    if (ids.length === 0) {
        alert("Please select at least one account to delete.");
        return;
    }

    if (!confirm("Are you sure you want to delete these " + ids.length + " accounts?")) {
        return;
    }

    let formData = new FormData();
    formData.append('dm_ids', ids.join(','));

    showLoader('Deleting accounts...');
    fetch('delete_bulk_accounts.php', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        if (data.status === 'success') {
            alert("Done! The selected accounts have been deleted successfully.");
            window.location.reload(); 
        } else {
            alert("Error: " + data.message);
        }
    })
    .catch(err => { console.error(err); alert("Request failed. Please try again."); })
    .finally(hideLoader);
}

function checkDownloadCookie() {
    if (document.cookie.indexOf('fileDownloadToken=success') !== -1) {
        document.cookie = 'fileDownloadToken=; expires=Thu, 01 Jan 1970 00:00:00 UTC; path=/;';
        document.querySelectorAll('.dm-checkbox').forEach(chk => { chk.checked = false; });
        const selectAllChk = document.getElementById('selectAll');
        if (selectAllChk) selectAllChk.checked = false;

        document.querySelectorAll('.item-checkbox').forEach(chk => { chk.checked = false; });
        document.querySelectorAll('.modal-select-all').forEach(chk => { chk.checked = false; });

        clearInterval(downloadTimer);
        hideLoader();
    }
}

const originalExecuteUnifiedExport = window.executeUnifiedExport;
if (typeof executeUnifiedExport === 'function') {
    window.executeUnifiedExport = function(format) {
        showLoader('Preparing your export...', 300000);
        originalExecuteUnifiedExport(format);
        downloadTimer = setInterval(checkDownloadCookie, 500);
    };
}

// Coverage starting 2026-01-01 or later uses the new template (no Debit/Credit Adj, Total Amount Due,
// Processed DM, System Generated DM or Difference). Must match DM_NEW_TEMPLATE_START in dm_period.php.
const DM_NEW_TEMPLATE_START = '2026-01-01';
const DM_LEGACY_ONLY_FIELDS = ['debit_adj', 'credit_adj', 'total_amount_due', 'debit_memo_details', 'system_generated_dm', 'difference'];
const DM_NEW_ONLY_FIELDS = ['excess_charges'];

function isNewTemplateForm(form) {
    const startInput = form.querySelector('input[name="coverage_start"]');
    const start = startInput ? startInput.value : '';
    return (start === '' || start >= DM_NEW_TEMPLATE_START);   // blank date on a new record -> new template
}

function applyFormMode(form, isNew) {
    DM_LEGACY_ONLY_FIELDS.forEach(n => {
        const box = form.querySelector('[data-field="' + n + '"]');
        if (box) box.classList.toggle('hidden', isNew);
    });
    DM_NEW_ONLY_FIELDS.forEach(n => {
        const box = form.querySelector('[data-field="' + n + '"]');
        if (box) box.classList.toggle('hidden', !isNew);
    });
    const finalLbl = form.querySelector('[data-lbl="final_dm"]');
    if (finalLbl) finalLbl.textContent = isNew ? 'Final Excess Charges (Excess - Add Ons)' : 'Final DM (Proc - Add)';
    const aoLbl = form.querySelector('[data-lbl="add_ons"]');
    if (aoLbl) aoLbl.textContent = isNew ? 'Add Ons (Telco System Error)' : 'Add Ons';
}

function calculateEditModalValues() {
    const form = document.getElementById('addEditForm');
    if (!form) return;

    const isNew = isNewTemplateForm(form);
    applyFormMode(form, isNew);

    let approvedPlan = parseFloat(form.querySelector('input[name="approve_plan"]').value) || 0;
    let currentCharges = parseFloat(form.querySelector('input[name="current_charges"]').value) || 0;
    let addOns = parseFloat(form.querySelector('input[name="add_ons"]').value) || 0;

    const setVal = (name, v) => {
        const el = form.querySelector('input[name="' + name + '"]');
        if (el) el.value = v.toFixed(2);
    };

    if (isNew) {
        // 2026 & forward:  Excess = Current - Approved Plan ;  Final Excess = Excess - Add Ons  (both floored at 0)
        const excess = Math.max(0, currentCharges - approvedPlan);
        const finalExcess = Math.max(0, excess - addOns);

        setVal('excess_charges', excess);
        setVal('final_dm', finalExcess);
        // Hidden compatibility fields: keep the list's DM total (sum of debit_memo_details) meaningful
        setVal('debit_memo_details', excess);
        setVal('system_generated_dm', excess);
        setVal('difference', 0);
    } else {
        // 2025 & backward: unchanged
        let processedDm = parseFloat(form.querySelector('input[name="debit_memo_details"]').value) || 0;
        let systemGeneratedDm = Math.max(0, currentCharges - approvedPlan);
        let difference = Math.max(0, processedDm - systemGeneratedDm);
        let finalDm = processedDm - addOns;

        setVal('system_generated_dm', systemGeneratedDm);
        setVal('difference', difference);
        setVal('final_dm', finalDm);
    }
}

['approve_plan', 'current_charges', 'debit_memo_details', 'add_ons', 'coverage_start'].forEach(name => {
    const el = document.querySelector(`input[name="${name}"]`);
    if (el) {
        el.removeEventListener('input', calculateEditModalValues);
        el.addEventListener('input', calculateEditModalValues);
        el.removeEventListener('change', calculateEditModalValues);
        el.addEventListener('change', calculateEditModalValues);
    }
});

function toggleMainGearDropdown(event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    const dropdown = document.getElementById('mainGearDropdown');
    if (dropdown) {
        dropdown.classList.toggle('hidden');
    }
}

function closeMainGearDropdown() {
    const dropdown = document.getElementById('mainGearDropdown');
    if (dropdown) {
        dropdown.classList.add('hidden');
    }
}

window.addEventListener('click', function(e) {
    const dropdown = document.getElementById('mainGearDropdown');
    if (dropdown && !dropdown.classList.contains('hidden')) {
        if (!e.target.closest('.relative')) {
            dropdown.classList.add('hidden');
        }
    }
});

// -------------------------------------------------------------------------
// DIRECT EMAIL HUB JS LOGIC INTEGRATION
// -------------------------------------------------------------------------
function sendEmailSelected() {
    let checkboxes = document.querySelectorAll('.dm-checkbox:checked');
    if (checkboxes.length === 0) return alert("Please select at least one account.");

    // only what is needed to open the email module: the checked debit memo ids + the coverage dates
    let dmIds = Array.from(new Set(Array.from(checkboxes).map(cb => parseInt(cb.value, 10)).filter(n => n > 0)));
    let globalStart = document.querySelector('input[name="start_date"]')?.value || '';
    let globalEnd = document.querySelector('input[name="end_date"]')?.value || '';

    showLoader('Preparing email preview...');

    (async () => {
        try {
            const CHUNK = 200;
            let allAccounts = [];
            for (let i = 0; i < dmIds.length; i += CHUNK) {
                const data = await dmFetchJson('list_dm.php?action=get_bulk_review_light', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({ dm_ids: dmIds.slice(i, i + CHUNK), start_date: globalStart, end_date: globalEnd })
                });
                if (data.status !== 'success') throw new Error(data.message || 'Server error');
                allAccounts = allAccounts.concat(data.accounts || []);
            }

            if (allAccounts.length > 0) {
                openBulkEmailReviewModal(allAccounts);
            } else {
                hideLoader();
                alert("No matching email records found.");
            }
        } catch (err) {
            hideLoader();
            alert("Error: " + err.message);
        }
    })();
}

// fetch -> JSON, with a readable error (and the server text in the console) when the reply is not JSON
async function dmFetchJson(url, options) {
    const res = await fetch(url, options);
    const text = await res.text();
    try {
        return JSON.parse(text);
    } catch (e) {
        console.error('Non-JSON response from ' + url + ' (HTTP ' + res.status + '):', text);
        const snippet = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().substring(0, 300);
        throw new Error('Server returned a non-JSON response (HTTP ' + res.status + ')' +
            (snippet ? ': ' + snippet : '. The request may have timed out - try fewer accounts.'));
    }
}

function openBulkEmailReviewModal(accountsList) {
    hideLoader();
    bulkAccountsCache = accountsList;
    renderBulkReviewTable();
    document.getElementById('bulkSummaryCount').innerText = `${accountsList.length} accounts loaded for review`;
    document.getElementById('bulkEmailReviewModal').style.display = 'flex';
}

function closeBulkEmailReviewModal() {
    document.getElementById('bulkEmailReviewModal').style.display = 'none';
}

/* ---------- send options: who gets an email (complete details / SOA / excess charges) ---------- */
function bulkOptOn(id) { const el = document.getElementById(id); return !!(el && el.checked); }
function bulkAnyOpt() { return bulkOptOn('optCompleteOnly') || bulkOptOn('optRequireSoa') || bulkOptOn('optExcessOnly'); }
// '' = will be sent, otherwise the reason it is skipped
function bulkSkipReason(acc) {
    if (!acc.has_dm || !acc.dm_id || acc.dm_id == 0) return 'No Debit Memo';
    const noEmail = !acc.recipient_email || !isValidEmail(String(acc.recipient_email).trim());
    if (bulkOptOn('optCompleteOnly')) {
        if (!acc.has_data) return 'No Data';
        if (noEmail) return 'Missing Email';
    }
    if (bulkOptOn('optRequireSoa') && !acc.has_soa) return 'Without SOA';
    if (bulkOptOn('optExcessOnly') && acc.excess !== undefined && acc.excess !== null && Number(acc.excess) < 1) return 'Below ₱1 Excess';
    return '';
}
function bulkUpdateSendCounters() {
    let send = 0, skip = 0;
    bulkAccountsCache.forEach(function (acc) { if (bulkSkipReason(acc)) skip++; else send++; });
    const a = document.getElementById('countWillSend'), b = document.getElementById('countWillSkip');
    if (a) a.innerText = send.toLocaleString();
    if (b) b.innerText = skip.toLocaleString();
}
function bulkSkipSummary() {
    if (!bulkAnyOpt()) return '';
    const by = {}; let total = 0;
    bulkAccountsCache.forEach(function (acc) {
        const r = bulkSkipReason(acc);
        if (r && r !== 'No Debit Memo') { by[r] = (by[r] || 0) + 1; total++; }
    });
    if (!total) return '';
    return 'Skipped ' + total.toLocaleString() + ' account(s) by your send options: ' +
        Object.keys(by).map(function (k) { return k + ' ' + by[k].toLocaleString(); }).join(', ');
}
function bulkOptChanged() { renderBulkReviewTable(); }

function renderBulkReviewTable() {
    const tbody = document.getElementById('bulkReviewTableBody');
    tbody.innerHTML = '';
    
    updateBulkStatusCounters();

    bulkAccountsCache.forEach((acc, idx) => {
        let tr = document.createElement('tr');
        tr.className = "hover:bg-slate-50/80 transition-colors border-b border-gray-100" + (bulkSkipReason(acc) ? " opacity-40" : "");
        
        let statusBadge = '';
        let previewButton = '';
        
        if (!acc.has_data || !acc.has_dm || acc.dm_id == 0) {
            statusBadge = '<span class="px-2.5 py-1 bg-gray-100 text-gray-600 rounded-lg text-[10px] font-bold block text-center border border-gray-200">⚪ No Data</span>';
            previewButton = '<button type="button" disabled class="px-3 py-1.5 bg-gray-50 text-gray-300 rounded-xl text-xs font-bold cursor-not-allowed">Preview</button>';
        } else if (!acc.recipient_email || !isValidEmail(acc.recipient_email.trim())) {
            statusBadge = '<span class="px-2.5 py-1 bg-rose-50 text-rose-700 rounded-lg text-[10px] font-bold block text-center border border-rose-200">🔴 Missing Email</span>';
            previewButton = `<button type="button" onclick="previewEmailBeforeSend(${acc.dm_id}, '', '${acc.start_date || ''}', '${acc.end_date || ''}')" class="px-3 py-1.5 bg-blue-50 text-blue-600 hover:bg-blue-100 rounded-xl text-xs font-bold transition-all shadow-xs">Preview</button>`;
        } else if (!acc.has_soa) {
            statusBadge = '<span class="px-2.5 py-1 bg-amber-50 text-amber-700 rounded-lg text-[10px] font-bold block text-center border border-amber-200">🟡 Without SOA</span>';
            previewButton = `<button type="button" onclick="previewEmailBeforeSend(${acc.dm_id}, '', '${acc.start_date || ''}', '${acc.end_date || ''}')" class="px-3 py-1.5 bg-blue-50 text-blue-600 hover:bg-blue-100 rounded-xl text-xs font-bold transition-all shadow-xs">Preview</button>`;
        } else {
            statusBadge = '<span class="px-2.5 py-1 bg-emerald-50 text-emerald-700 rounded-lg text-[10px] font-bold block text-center border border-emerald-200">🟢 Ready</span>';
            previewButton = `<button type="button" onclick="previewEmailBeforeSend(${acc.dm_id}, '', '${acc.start_date || ''}', '${acc.end_date || ''}')" class="px-3 py-1.5 bg-blue-50 text-blue-600 hover:bg-blue-100 rounded-xl text-xs font-bold transition-all shadow-xs">Preview</button>`;
        }
        
        let coverageDisplay = (acc.start_date && acc.end_date) ? 
            `<span class="text-[11px] font-mono font-medium ${!acc.has_data ? 'text-gray-400 line-through' : 'text-blue-600'}">${acc.start_date} to ${acc.end_date}</span>` : 
            `<span class="text-[10px] text-gray-400 italic">No Date</span>`;

        tr.innerHTML = `
            <td class="p-3 text-center align-middle">${statusBadge}</td>
            <td class="p-3 font-semibold text-gray-900 align-middle">${acc.account_number} <br><span class="text-[10px] text-gray-500 font-normal">${acc.company || ''}</span></td>
            <td class="p-3 align-middle">${coverageDisplay}</td>
            <td class="p-3 align-middle"><input type="email" value="${acc.recipient_email || ''}" oninput="updateRecipientEmailAndRefresh(${idx}, this.value)" class="w-full p-2 border border-gray-200 rounded-xl text-xs bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none transition-all shadow-xs" placeholder="Enter recipient email..."></td>
            <td class="p-3 align-middle"><input type="text" value="${acc.cc_emails || ''}" oninput="bulkAccountsCache[${idx}].cc_emails = this.value" class="w-full p-2 border border-gray-200 rounded-xl text-xs bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none transition-all shadow-xs" placeholder="CC emails..."></td>
            <td class="p-3 text-center align-middle">${previewButton}</td>
        `;
        tbody.appendChild(tr);
    });
}

function updateRecipientEmailAndRefresh(index, value) {
    bulkAccountsCache[index].recipient_email = value;
    let acc = bulkAccountsCache[index];
    const tbody = document.getElementById('bulkReviewTableBody');
    
    if (tbody && tbody.rows[index]) {
        const statusCell = tbody.rows[index].cells[0];
        let statusBadge = '';
        
        if (!acc.has_data || !acc.has_dm || acc.dm_id == 0) {
            statusBadge = '<span class="px-2.5 py-1 bg-gray-100 text-gray-600 rounded-lg text-[10px] font-bold block text-center border border-gray-200">⚪ No Data</span>';
        } else if (!acc.recipient_email || !isValidEmail(acc.recipient_email.trim())) {
            statusBadge = '<span class="px-2.5 py-1 bg-rose-50 text-rose-700 rounded-lg text-[10px] font-bold block text-center border border-rose-200">🔴 Missing Email</span>';
        } else if (!acc.has_soa) {
            statusBadge = '<span class="px-2.5 py-1 bg-amber-50 text-amber-700 rounded-lg text-[10px] font-bold block text-center border border-amber-200">🟡 Without SOA</span>';
        } else {
            statusBadge = '<span class="px-2.5 py-1 bg-emerald-50 text-emerald-700 rounded-lg text-[10px] font-bold block text-center border border-emerald-200">🟢 Ready</span>';
        }
        
        statusCell.innerHTML = statusBadge;
        if (tbody.rows[index]) tbody.rows[index].classList.toggle('opacity-40', !!bulkSkipReason(acc));
    }

    updateBulkStatusCounters();
}

function updateBulkStatusCounters() {
    let readyCount = 0;
    let missingEmailCount = 0;
    let missingSoaCount = 0;
    let noDataCount = 0;

    bulkAccountsCache.forEach(acc => {
        if (!acc.has_data || !acc.has_dm || acc.dm_id == 0) {
            noDataCount++;
        } else if (!acc.recipient_email || !isValidEmail(acc.recipient_email.trim())) {
            missingEmailCount++;
        } else if (!acc.has_soa) {
            missingSoaCount++;
        } else {
            readyCount++;
        }
    });

    document.getElementById('countReady').innerText = readyCount;
    document.getElementById('countMissingEmail').innerText = missingEmailCount;
    document.getElementById('countMissingSOA').innerText = missingSoaCount;
    document.getElementById('countNoData').innerText = noDataCount;
        bulkUpdateSendCounters();
}

function switchPreviewMode(mode) {
    const visualContainer = document.getElementById('visualPreviewContainer');
    const codeTextarea = document.getElementById('preview_body');
    const btnVisual = document.getElementById('btnVisualTab');
    const btnCode = document.getElementById('btnCodeTab');

    if (mode === 'visual') {
        visualContainer.style.display = 'block';
        codeTextarea.classList.add('hidden');
        btnVisual.className = "px-3 py-1 bg-white shadow-xs text-xs font-bold text-blue-600 rounded-md transition-all";
        btnCode.className = "px-3 py-1 text-xs font-bold text-gray-600 rounded-md transition-all";
        visualContainer.innerHTML = codeTextarea.value;
    } else {
        visualContainer.style.display = 'none';
        codeTextarea.classList.remove('hidden');
        btnCode.className = "px-3 py-1 bg-white shadow-xs text-xs font-bold text-blue-600 rounded-md transition-all";
        btnVisual.className = "px-3 py-1 text-xs font-bold text-gray-600 rounded-md transition-all";
    }
}

function syncVisualPreviewFromCode() {
    const codeTextarea = document.getElementById('preview_body');
    const visualContainer = document.getElementById('visualPreviewContainer');
    visualContainer.innerHTML = codeTextarea.value;
}

function previewEmailBeforeSend(dmId, itemIds = '', startDate = '', endDate = '') {
    if (!dmId || dmId == 0) {
       alert("No Debit Memo found for this account. Cannot preview.");
        return;
    }

    let cachedAccount = bulkAccountsCache.find(acc => acc.dm_id == dmId || acc.account_number == dmId);

    if (cachedAccount) {
        document.getElementById('preview_dm_id').value = cachedAccount.dm_id || dmId;
        document.getElementById('preview_item_ids').value = itemIds;
        document.getElementById('preview_start_date').value = cachedAccount.start_date || startDate;
        document.getElementById('preview_end_date').value = cachedAccount.end_date || endDate;
        document.getElementById('preview_to').value = cachedAccount.recipient_email || '';
        document.getElementById('preview_cc').value = cachedAccount.cc_emails || '';
        document.getElementById('preview_subject').value = cachedAccount.subject || '';
        
        const bodyContent = cachedAccount.html_content || '';
        document.getElementById('preview_body').value = bodyContent;
        document.getElementById('visualPreviewContainer').innerHTML = bodyContent;

        switchPreviewMode('visual');

        // BAGONG URL: list_dm.php
        let fetchUrl = `list_dm.php?action=get_email_preview&dm_id=${dmId}&item_ids=${itemIds}&start_date=${cachedAccount.start_date || startDate}&end_date=${cachedAccount.end_date || endDate}`;

        
fetch(fetchUrl)
    .then(res => res.json())
    .then(data => {
        if (data.status !== 'success') {
            throw new Error(data.message || 'Failed to load email preview.');
        }

        // Load the generated email template from PHP
        const subjectInput = document.getElementById('preview_subject');
        const bodyTextarea = document.getElementById('preview_body');
        const visualContainer = document.getElementById('visualPreviewContainer');

        subjectInput.value = data.subject || '';
        bodyTextarea.value = data.html_content || '';

        // Render the email template in Visual Preview
        visualContainer.innerHTML = bodyTextarea.value;
        switchPreviewMode('visual');

        // Continue loading attachments
        let attContainer = document.getElementById('preview_attachments_container');
        attContainer.innerHTML = '';

        if (data.attachments && data.attachments.length > 0) {
            data.attachments.forEach((att) => {
                const label = document.createElement('label');
                label.className = 'flex items-center gap-2 py-0.5 px-1 hover:bg-gray-100 rounded cursor-pointer';

                const checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.name = 'selected_attachments[]';
                checkbox.value = att.path;
                checkbox.checked = true;
                checkbox.className = 'rounded border-gray-300 text-blue-600';

                const span = document.createElement('span');
                span.className = 'font-medium text-gray-700';
                span.textContent = att.name;

                label.append(checkbox, span);
                attContainer.appendChild(label);
            });
        } else {
            attContainer.innerHTML =
                '<span class="text-gray-400 italic">No attachments found.</span>';
        }

        document.getElementById('emailPreviewModal').style.display = 'flex';
    })
    .catch(err => {
        console.error('Email preview error:', err);
        alert('Unable to load email preview: ' + err.message);
    });

    }
}

function closeEmailPreviewModal() {
    document.getElementById('emailPreviewModal').style.display = 'none';
}

function submitConfirmedEmail() {
    const dmId = document.getElementById('preview_dm_id').value;
    const itemIds = document.getElementById('preview_item_ids').value; // <--- Kunin ang item_ids mula sa hidden input

    if (!dmId || dmId == 0) {
        alert("Cannot send email because there is no valid Debit Memo ID.");
        return;
    }

    const form = document.getElementById('emailPreviewForm');
    const formData = new FormData(form);

    const recipientEmail = document.getElementById('preview_to').value.trim();
    const ccEmails = document.getElementById('preview_cc').value.trim();
    const subject = document.getElementById('preview_subject').value.trim();
    const body = document.getElementById('preview_body').value;

    if (!recipientEmail) {
        alert("Please enter a recipient email address.");
        return;
    }

    formData.append('recipient_email', recipientEmail);
    formData.append('cc_emails', ccEmails);
    formData.append('subject', subject);
    formData.append('html_content', body);

    formData.append('dm_ids', dmId);
    formData.append('item_ids', itemIds); // <--- IPASA ANG ITEM_IDS SA DISPATCH
    formData.append('bulk_recipients', JSON.stringify([recipientEmail]));
    formData.append('bulk_ccs', JSON.stringify([ccEmails]));
    formData.append('bulk_subjects', JSON.stringify([subject]));
    formData.append('bulk_bodies', JSON.stringify([body]));

    closeEmailPreviewModal();
    executeDispatchFetch(formData, 1);
}

function proceedBulkDispatchFromModal() {
    let validAccounts = bulkAccountsCache.filter(acc => acc.has_dm && acc.dm_id && acc.dm_id != 0 && !bulkSkipReason(acc));

    if (validAccounts.length === 0) {
        alert(bulkAnyOpt() ? "No account matches your send options. Untick an option or fix the missing details." : "No valid account with Debit Memo found.");
        return;
    }

    window.bulkSkipNote = bulkSkipSummary();   // shown at the top of the live log
    closeBulkEmailReviewModal();
    
    let dmIds = validAccounts.map(acc => acc.dm_id);
    let itemIdsArr = validAccounts.map(acc => acc.item_ids || ''); // <--- KUNIN ANG ITEM_IDS
    let recipients = validAccounts.map(acc => acc.recipient_email || '');
    let ccs = validAccounts.map(acc => acc.cc_emails || '');
    let startDates = validAccounts.map(acc => acc.start_date || '');
    let endDates = validAccounts.map(acc => acc.end_date || '');
    let subjects = validAccounts.map(acc => acc.subject || '');
    let bodies = validAccounts.map(acc => acc.html_content || '');

    let formData = new FormData();
    formData.append('dm_ids', dmIds.join(','));
    formData.append('bulk_item_ids', JSON.stringify(itemIdsArr)); // <--- IPASA SA FORM DATA
    formData.append('bulk_recipients', JSON.stringify(recipients));
    formData.append('bulk_ccs', JSON.stringify(ccs));
    formData.append('bulk_start_dates', JSON.stringify(startDates));
    formData.append('bulk_end_dates', JSON.stringify(endDates));
    formData.append('bulk_subjects', JSON.stringify(subjects));
    formData.append('bulk_bodies', JSON.stringify(bodies));

    executeDispatchFetch(formData, dmIds.length);
}

async function executeDispatchFetch(formData, countNum) {
    const progressModal = document.getElementById('dispatchProgressModal');
    const progressBar = document.getElementById('dispatchProgressBar');
    const progressText = document.getElementById('dispatchProgressText');
    const progressLog = document.getElementById('dispatchProgressLog');
    const closeBtn = document.getElementById('closeDispatchModalBtn');
    const progressPercent = document.getElementById('dispatchProgressPercent');
    const batchProgressCounter = document.getElementById('batchProgressCounter');

    if (progressModal) progressModal.style.display = 'flex';
    if (progressBar) progressBar.style.width = '0%';
    if (progressPercent) progressPercent.innerText = '0%';
    if (progressText) progressText.innerText = `Starting dispatch process for ${countNum} account(s)...`;
    if (progressLog) progressLog.innerHTML = `<div>Initializing connection...</div>`;
    if (closeBtn) closeBtn.style.display = 'none';

    let dmIds = formData.get('dm_ids').split(',').filter(id => id.trim() !== '');
    
    // Support single item_ids OR bulk_item_ids array
    let rawSingleItemIds = formData.get('item_ids') || '';
    let bulkItemIdsArr = JSON.parse(formData.get('bulk_item_ids') || '[]');

    let recipients = JSON.parse(formData.get('bulk_recipients') || '[]');
    let ccs = JSON.parse(formData.get('bulk_ccs') || '[]');
    let startDates = JSON.parse(formData.get('bulk_start_dates') || '[]');
    let endDates = JSON.parse(formData.get('bulk_end_dates') || '[]');
    let subjects = JSON.parse(formData.get('bulk_subjects') || '[]');
    let bodies = JSON.parse(formData.get('bulk_bodies') || '[]');

    const chunkSize = 25;   // accounts per request: bigger = fewer SMTP reconnects (keep <= ~30 to stay under the server time limit)
    let totalProcessed = 0;
    let totalSuccess = 0;
    let totalFail = 0;
    let totalBatches = Math.ceil(dmIds.length / chunkSize);
    let currentBatchIndex = 0;
    
    let accumulatedReports = []; 
    progressLog.innerHTML = '';
    if (window.bulkSkipNote) { progressLog.innerHTML += '<div class="text-amber-300">' + window.bulkSkipNote + '</div>'; window.bulkSkipNote = ''; }

    for (let i = 0; i < dmIds.length; i += chunkSize) {
        currentBatchIndex++;
        if (batchProgressCounter) {
            batchProgressCounter.innerText = `Batch ${currentBatchIndex}/${totalBatches}`;
        }

        // Build the email text for THIS batch only (the review window opens without it)
        if (rawSingleItemIds === '') {
            let need = [];
            for (let k = i; k < Math.min(i + chunkSize, dmIds.length); k++) {
                if (!bodies[k]) need.push(k);
            }
            if (need.length > 0) {
                try {
                    const cdata = await dmFetchJson('list_dm.php?action=get_bulk_email_content', {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json'},
                        body: JSON.stringify({ items: need.map(k => ({ dm_id: dmIds[k], start_date: startDates[k] || '', end_date: endDates[k] || '' })) })
                    });
                    if (cdata.status === 'success' && Array.isArray(cdata.items)) {
                        cdata.items.forEach((it, n) => {
                            subjects[need[n]] = it.subject || '';
                            bodies[need[n]] = it.html_content || '';
                        });
                    }
                } catch (cErr) {
                    progressLog.innerHTML += `<div class="text-rose-400">Could not prepare the email text for batch ${currentBatchIndex}: ${cErr.message}</div>`;
                }
            }
        }

        let chunkDmIds = dmIds.slice(i, i + chunkSize);
        let chunkRecipients = recipients.slice(i, i + chunkSize);
        let chunkCcs = ccs.slice(i, i + chunkSize);
        let chunkStartDates = startDates.slice(i, i + chunkSize);
        let chunkEndDates = endDates.slice(i, i + chunkSize);
        let chunkSubjects = subjects.slice(i, i + chunkSize);
        let chunkBodies = bodies.slice(i, i + chunkSize);

        let isLastBatch = (i + chunkSize >= dmIds.length) ? '1' : '0';

        let chunkFormData = new FormData();
        chunkFormData.append('dm_ids', chunkDmIds.join(','));
        
        // Pass single item_ids or sliced bulk_item_ids
        if (rawSingleItemIds !== '') {
            chunkFormData.append('item_ids', rawSingleItemIds);
        }
        if (bulkItemIdsArr.length > 0) {
            let chunkItemIds = bulkItemIdsArr.slice(i, i + chunkSize);
            chunkFormData.append('bulk_item_ids', JSON.stringify(chunkItemIds));
        }

        chunkFormData.append('bulk_recipients', JSON.stringify(chunkRecipients));
        chunkFormData.append('bulk_ccs', JSON.stringify(chunkCcs));
        chunkFormData.append('bulk_start_dates', JSON.stringify(chunkStartDates));
        chunkFormData.append('bulk_end_dates', JSON.stringify(chunkEndDates));
        chunkFormData.append('bulk_subjects', JSON.stringify(chunkSubjects));
        chunkFormData.append('bulk_bodies', JSON.stringify(chunkBodies));
        chunkFormData.append('is_final_batch', isLastBatch);
        chunkFormData.append('accumulated_reports', JSON.stringify(accumulatedReports));

        let fileInput = document.getElementById('additional_attachments');
        if (fileInput && fileInput.files.length > 0 && i === 0) {
            for (let f = 0; f < fileInput.files.length; f++) {
                chunkFormData.append('additional_attachments[]', fileInput.files[f]);
            }
        }

        try {
            let response = await fetch('send_bulk_email.php', {
                method: 'POST',
                body: chunkFormData
            });

            if (!response.ok) throw new Error(`HTTP error! Status: ${response.status}`);

            let data = await response.json();

            if (data.status === 'success') {
                totalSuccess += data.success_count || 0;
                totalFail += data.fail_count || 0;
                totalProcessed += chunkDmIds.length;

                if (data.accumulated_reports) {
                    accumulatedReports = data.accumulated_reports;
                }

                let percent = Math.round((totalProcessed / dmIds.length) * 100);
                if (progressBar) progressBar.style.width = percent + '%';
                if (progressPercent) progressPercent.innerText = percent + '%';
                if (progressText) progressText.innerText = `Processed: ${totalProcessed} / ${dmIds.length} accounts (${percent}%)`;

                if (data.success_details) {
                    data.success_details.forEach(succ => { progressLog.innerHTML += `<div class="text-emerald-400">+ ${succ}</div>`; });
                }
                if (data.failed_details) {
                    data.failed_details.forEach(err => { progressLog.innerHTML += `<div class="text-rose-400">- ${err}</div>`; });
                }
                progressLog.scrollTop = progressLog.scrollHeight;
            } else {
                progressLog.innerHTML += `<div class="text-rose-400">Batch error: ${data.message}</div>`;
            }
        } catch (error) {
            progressLog.innerHTML += `<div class="text-rose-400">Exception: ${error.message}</div>`;
        }
    }

    if (progressText) {
        progressText.innerHTML = `Completed! <span style="color: #10b981; font-weight: bold;">Success: ${totalSuccess}</span>, <span style="color: ${totalFail > 0 ? '#ef4444' : '#64748b'}; font-weight: bold;">Failed: ${totalFail}</span>`;
    }
    if (closeBtn) closeBtn.style.display = 'block';
}

function closeDispatchModal() {
    const modal = document.getElementById('dispatchProgressModal');
    if (modal) modal.style.display = 'none';
    window.location.reload();
}

let currentSortColumn = '';
let currentSortDirection = 'asc';

function sortBulkTable(column) {
    if (currentSortColumn === column) {
        currentSortDirection = currentSortDirection === 'asc' ? 'desc' : 'asc';
    } else {
        currentSortColumn = column;
        currentSortDirection = 'asc';
    }

    ['status', 'account', 'coverage'].forEach(col => {
        const iconEl = document.getElementById(`sortIcon_${col}`);
        if (iconEl) iconEl.innerHTML = '';
    });

    const activeIconEl = document.getElementById(`sortIcon_${column}`);
    if (activeIconEl) {
        activeIconEl.innerHTML = currentSortDirection === 'asc' ? '<i class="las la-sort-amount-up"></i>' : '<i class="las la-sort-amount-down"></i>';
    }

    bulkAccountsCache.sort((a, b) => {
        let valA = '', valB = '';

        if (column === 'status') {
            valA = (!a.has_data || !a.has_dm || a.dm_id == 0) ? '3' : (!a.recipient_email || a.recipient_email.trim() === '' ? '0' : (!a.has_soa ? '1' : '2'));
            valB = (!b.has_data || !b.has_dm || b.dm_id == 0) ? '3' : (!b.recipient_email || b.recipient_email.trim() === '' ? '0' : (!b.has_soa ? '1' : '2'));
        } else if (column === 'account') {
            valA = a.account_number || '';
            valB = b.account_number || '';
        } else if (column === 'coverage') {
            valA = a.start_date || '';
            valB = b.start_date || '';
        }

        if (valA < valB) return currentSortDirection === 'asc' ? -1 : 1;
        if (valA > valB) return currentSortDirection === 'asc' ? 1 : -1;
        return 0;
    });

    renderBulkReviewTable();
}

function isValidEmail(email) {
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
}

function openEmailHubModal() {
    document.getElementById('emailHubInputModal').style.display = 'flex';
}

function closeEmailHubModal() {
    document.getElementById('emailHubInputModal').style.display = 'none';
}

function switchEmailHubTab(tabNumber) {
    const tab1 = document.getElementById('emailHubTab1');
    const tab2 = document.getElementById('emailHubTab2');
    const btn1 = document.getElementById('tabBtn1');
    const btn2 = document.getElementById('tabBtn2');

    if (tabNumber === 1) {
        tab1.style.display = 'block';
        tab2.style.display = 'none';
        btn1.className = "flex-1 pb-2 text-xs font-bold text-amber-600 border-b-2 border-amber-600 transition-all uppercase tracking-wider";
        btn2.className = "flex-1 pb-2 text-xs font-bold text-gray-400 border-b-2 border-transparent hover:text-gray-600 transition-all uppercase tracking-wider";
    } else {
        tab1.style.display = 'none';
        tab2.style.display = 'block';
        btn2.className = "flex-1 pb-2 text-xs font-bold text-amber-600 border-b-2 border-amber-600 transition-all uppercase tracking-wider";
        btn1.className = "flex-1 pb-2 text-xs font-bold text-gray-400 border-b-2 border-transparent hover:text-gray-600 transition-all uppercase tracking-wider";
    }
}

function updateEmailHubPasteCount() {
    const text = document.getElementById('pasteAccountInput').value;
    const lines = text.split('\n').filter(line => line.trim() !== '');
    document.getElementById('pasteItemCount').innerText = `${lines.length} item${lines.length === 1 ? '' : 's'} found`;
}

function handleCsvFileSelect(input) {
    if (input.files && input.files[0]) {
        document.getElementById('selectedCsvFileName').innerText = "Selected File: " + input.files[0].name;
    }
}

function downloadEmailCsvTemplate() {
    const csvContent = "data:text/csv;charset=utf-8,account_number,start_date,end_date,custom_to,custom_cc,custom_subject,custom_body\n" +
        "6020304543,1/1/2026,1/31/2026,,,, \n" +
        "1157296866,1/1/2026,1/31/2026,client.b@company.com,,, \n" +
        "9988776655,1/1/2026,1/31/2026,client.c@company.com,accounting@company.com,Statement of Account Notice,\"Hello Client C, attached is your billing statement for review.\"";
    
    const encodedUri = encodeURI(csvContent);
    const link = document.createElement("a");
    link.setAttribute("href", encodedUri);
    link.setAttribute("download", "email_hub_custom_template.csv");
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

function processPasteEmailHub() {
    const pastedText = document.getElementById('pasteAccountInput').value.trim();
    const startDate = document.getElementById('hubStartDate').value;
    const endDate = document.getElementById('hubEndDate').value;

    if (!pastedText) {
        alert("Please paste account numbers or emails first.");
        return;
    }
    
    closeEmailHubModal();
    showLoader('Looking up accounts...');

    // BAGONG URL: list_dm.php
    fetch('list_dm.php?action=get_dm_ids_by_paste', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ 
            pasted_text: pastedText,
            start_date: startDate,
            end_date: endDate
        })
    })
    .then(async res => {
        const text = await res.text();
        try { return JSON.parse(text); } catch (e) { throw new Error("Server returned non-JSON response."); }
    })
    .then(data => {
        if (data.status === 'success' && data.accounts && data.accounts.length > 0) {
            openBulkEmailReviewModal(data.accounts);
        } else {
            hideLoader();
            alert("No matching records found for the pasted list.");
        }
    })
    .catch(err => {
        hideLoader();
        alert("An error occurred: " + err.message);
    });
}

function processCsvEmailHub() {
    const fileInput = document.getElementById('csvEmailFile');
    if (!fileInput.files || fileInput.files.length === 0) {
        alert('Please select a CSV file to upload first.');
        return;
    }
    
    closeEmailHubModal();
    showLoader('Reading your CSV file...');
    
    const formData = new FormData();
    formData.append('csv_file', fileInput.files[0]);

    // BAGONG URL: list_dm.php
    fetch('list_dm.php?action=get_dm_ids_by_csv', {
        method: 'POST',
        body: formData
    })
    .then(async res => {
        const text = await res.text();
        try { return JSON.parse(text); } catch (e) { throw new Error("Server returned non-JSON response."); }
    })
    .then(data => {
        if (data.status === 'success' && data.accounts && data.accounts.length > 0) {
            openBulkEmailReviewModal(data.accounts);
        } else {
            hideLoader();
            alert("No valid records found in the uploaded CSV file.");
        }
    })
    .catch(err => {
        hideLoader();
        alert("An error occurred: " + err.message);
    });
}

function sendEmailBreakdownSelected() {
    const checkedBoxes = document.querySelectorAll('#modalContentBody .item-checkbox:checked');
    
    if (checkedBoxes.length === 0) {
        alert("Please select at least one record to send an email.");
        return;
    }

    if (!activeDmId || activeDmId == 0) {
        alert("Error: Active account ID not found.");
        return;
    }

    const startDateInput = document.querySelector('input[name="start_date"]');
    const endDateInput = document.querySelector('input[name="end_date"]');
    const startDate = startDateInput ? startDateInput.value : '';
    const endDate = endDateInput ? endDateInput.value : '';

    const itemIds = Array.from(checkedBoxes).map(cb => cb.value).join(',');
    const accountText = document.getElementById('modalAccountNumber').innerText;
    const accountNumber = accountText.replace('Account Number:', '').trim();

    showLoader('Loading email preview...');

    fetch(`list_dm.php?action=get_email_preview&dm_id=${activeDmId}&item_ids=${itemIds}&start_date=${startDate}&end_date=${endDate}`)
    .then(async res => {
        const text = await res.text();
        try { return JSON.parse(text); } catch (e) { throw new Error("Server returned non-JSON response."); }
    })
    .then(data => {
        hideLoader();

        if (data.status === 'success') {
            // ISINAMA ANG item_ids SA CACHE
            bulkAccountsCache = [{
                dm_id: activeDmId,
                item_ids: itemIds, // <--- IMPORTANT
                account_number: accountNumber,
                recipient_email: data.recipient_email || '',
                cc_emails: data.cc_emails || '',
                subject: data.subject || '',
                html_content: data.html_content || '',
                start_date: startDate,
                end_date: endDate
            }];

            previewEmailBeforeSend(activeDmId, itemIds, startDate, endDate);
        } else {
            alert("Error: " + (data.message || "Failed to load email preview."));
        }
    })
    .catch(err => {
        hideLoader();
        alert("Error: " + err.message);
    });
}
function toggleUnifiedFilterMenu(event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    const menu = document.getElementById('unifiedFilterMenu');
    if (menu) {
        menu.classList.toggle('hidden');
    }
}

// Close the unified dropdown when clicking outside
window.addEventListener('click', function(e) {
    const menu = document.getElementById('unifiedFilterMenu');
    if (menu && !menu.classList.contains('hidden')) {
        if (!e.target.closest('.relative')) {
            menu.classList.add('hidden');
        }
    }
});
</script>

<?php
$content = ob_get_clean();
render_layout("Debit Memo Statements Management", $content);
?>