<?php
/**
 * reports_recipients.php
 *
 * Helpers para sa "BU Admin & President" report sa loob ng reports.php.
 *
 *  - Totals by Group      -> President Email + PDF Summary Attachment (Group, Department, Employee ID, Employee Name, Account Number, Mobile Number, Approved Plan, Current Charges, Excess Charges)
 *  - Totals by Department -> BU Admin & Coordinator Email + PDF Summary Attachment (Department, Employee ID, Employee Name, Account Number, Mobile Number, Approved Plan, Current Charges, Excess Charges)
 *  - Naka-attach rin ang individual Debit Memo PDF ng bawat account.
 */

require_once __DIR__ . '/dm_period.php';

if (!function_exists('getBuAdminEmailTemplate')) {
    require_once __DIR__ . '/email_template.php';
}

// -------------------------------------------------------------------------
// ROLES & COLUMN MAPPINGS
// -------------------------------------------------------------------------
require_once __DIR__ . '/org_mapping.php';

function rp_rcp_roles() {
    return array(
        'president' => array('label' => 'Group President', 'name_col' => 'president', 'email_col' => 'president_email'),
        'bu_admin'  => array('label' => 'BU Admin',        'name_col' => 'bu_admin_coordinator', 'email_col' => 'bu_admin_coordinator_email'),
    );
}

function rp_rcp_role($v) {
    $roles = rp_rcp_roles();
    return isset($roles[$v]) ? $v : 'bu_admin';
}

function rp_rcp_csrf() {
    if (empty($_SESSION['rcp_csrf'])) {
        $_SESSION['rcp_csrf'] = bin2hex(function_exists('random_bytes') ? random_bytes(16) : md5(uniqid('', true)));
    }
    return $_SESSION['rcp_csrf'];
}

function rp_rcp_detect_columns($conn) {
    static $cols = null;
    if ($cols === null) {
        try {
            $cols = array();
            $stmt = $conn->query("DESCRIBE account_emails");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cols[strtolower($row['Field'])] = $row['Field'];
            }
        } catch (Exception $e) {
            $cols = array();
        }
    }
    return $cols;
}

// -------------------------------------------------------------------------
// DATA FETCHING
// -------------------------------------------------------------------------
function rp_rcp_amount_sql($conn, $col) {
    static $types = null;
    if ($types === null) {
        $types = array();
        try {
            $st = $conn->query("DESCRIBE debit_memo_items");
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) { $types[strtolower($r['Field'])] = strtolower($r['Type']); }
        } catch (Exception $e) {
            $types = array();
        }
    }
    $t = isset($types[$col]) ? $types[$col] : '';
    if ($t !== '' && preg_match('/^(decimal|numeric|int|bigint|smallint|mediumint|tinyint|float|double)/', $t)) {
        return "COALESCE(dmi.$col, 0)";
    }
    return rp_clean_amount_sql('dmi.' . $col);
}

function rp_rcp_fetch($conn, array $f, $role = '', $use_cache = true) {
    $keys = array();
    foreach (array('start_date', 'end_date', 'grp', 'department', 'q', 'search_by', 'excess_only', 'companies', 'carriers') as $k) {
        $v = isset($f[$k]) ? $f[$k] : '';
        $keys[] = is_array($v) ? implode(',', $v) : (string)$v;
    }
    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rcp_' . md5(implode('|', $keys)) . '.cache';

    if ($use_cache && empty($_GET['refresh']) && is_file($file) && (time() - filemtime($file)) < 120) {
        $raw = @file_get_contents($file);
        $data = $raw !== false ? @unserialize($raw, array('allowed_classes' => false)) : false;
        if (is_array($data)) return rp_rcp_org_enrich($conn, $data);
    }

    $rows = rp_rcp_fetch_uncached($conn, $f);
    if ($use_cache) { @file_put_contents($file, serialize($rows), LOCK_EX); }
    return rp_rcp_org_enrich($conn, $rows);
}

function rp_rcp_fetch_uncached($conn, array $f) {
    $db_cols = rp_rcp_detect_columns($conn);

    $pick = function ($names) use ($db_cols) {
        foreach ($names as $n) {
            if (isset($db_cols[$n])) return 'ae.' . $db_cols[$n];
        }
        return "''";
    };

    $pres_col        = $pick(array('president', 'president_name'));
    $pres_email_col  = $pick(array('president_email'));
    $head_col        = $pick(array('bu_head'));
    $head_email_col  = $pick(array('bu_head_email'));
    $coord_col       = $pick(array('bu_admin_coordinator', 'bu_admin_name', 'bu_coordinator'));
    $coord_email_col = $pick(array('bu_admin_coordinator_email', 'bu_admin_email', 'bu_coordinator_email'));
    $emp_email_col   = $pick(array('email_address'));
    $emp_status_col  = $pick(array('employee_status'));
    $other_cc_col    = $pick(array('other_cc'));
    $company_col     = $pick(array('company'));
    $type_col        = $pick(array('account_type'));
    $co_expr         = "COALESCE(NULLIF(TRIM($company_col), ''), TRIM(dm.company))";

    $cc = rp_rcp_amount_sql($conn, 'current_charges');
    $ap = rp_rcp_amount_sql($conn, 'approved_plan');
    $processed_dm = rp_rcp_amount_sql($conn, 'debit_memo_details');
    $add_ons = rp_rcp_amount_sql($conn, 'add_ons');
    // Excess per row:
    //   2025 & backward -> Final DM            = Processed DM - Add Ons
    //   2026 & forward  -> Final Excess Charges = (Current Charges - Approved Plan) - Add Ons   (both floored at 0)
    $dd = "(CASE WHEN dmi.coverage_start >= '" . DM_NEW_TEMPLATE_START . "'
                 THEN GREATEST(0, GREATEST(0, ($cc) - ($ap)) - ($add_ons))
                 ELSE (($processed_dm) - ($add_ons)) END)";

    $item_where = '';
    $params = array();
    if (!empty($f['start_date'])) { $item_where .= " AND dmi.coverage_start >= ?"; $params[] = $f['start_date']; }
    if (!empty($f['end_date']))   { $item_where .= " AND dmi.coverage_start <= ?"; $params[] = $f['end_date']; }
    // Telco / Carrier (checkbox list, includes the "OTHER" carrier)
    $carriers = rp_rcp_arr(isset($f['carriers']) ? $f['carriers'] : array());
    if (!empty($carriers)) {
        $item_where .= " AND TRIM(dmi.carrier_name) IN (" . implode(',', array_fill(0, count($carriers), '?')) . ")";
        foreach ($carriers as $c) { $params[] = $c; }
    }

    $where = '';
    if (!empty($f['grp']))        { $where .= " AND ae.group_name = ?";  $params[] = $f['grp']; }
    if (!empty($f['department'])) { $where .= " AND ae.department = ?"; $params[] = $f['department']; }
    // Company (checkbox list, debit_memos.company)
    $companies = rp_rcp_arr(isset($f['companies']) ? $f['companies'] : array());
    if (!empty($companies)) {
        $where .= " AND $co_expr IN (" . implode(',', array_fill(0, count($companies), '?')) . ")";
        foreach ($companies as $c) { $params[] = $c; }
    }
    // With excess charges only: hide accounts whose excess is zero
    if (!empty($f['excess_only'])) { $where .= " AND t.excess >= 1"; }
    if (!empty($f['q'])) {
        $like = '%' . $f['q'] . '%';
        $sb   = isset($f['search_by']) ? (string)$f['search_by'] : 'all';
        $map  = array('account_number' => 'ae.account_number', 'name' => 'ae.full_name', 'employee_id' => 'ae.employee_id',
                      'group' => 'ae.group_name', 'department' => 'ae.department', 'company' => $co_expr);
        if (isset($map[$sb])) {
            $where .= " AND " . $map[$sb] . " LIKE ?";
            $params[] = $like;
        } else {
            $where .= " AND (ae.account_number LIKE ? OR ae.full_name LIKE ? OR ae.employee_id LIKE ? OR ae.department LIKE ? OR ae.group_name LIKE ? OR $co_expr LIKE ?)";
            array_push($params, $like, $like, $like, $like, $like, $like);
        }
    }

    $sql = "SELECT dm.dm_id, ae.account_number, ae.full_name, ae.employee_id, ae.mobile_number, ae.group_name,
                   ae.department, $co_expr AS company_name,
                   $pres_col AS president_name, $pres_email_col AS president_email,
                   $head_col AS bu_head_name, $head_email_col AS bu_head_email,
                   $coord_col AS coord_name, $coord_email_col AS coord_email,
                   $emp_email_col AS employee_email, $emp_status_col AS employee_status, $other_cc_col AS other_cc, $type_col AS account_type,
                   t.cur, t.plan, t.excess
            FROM (
                SELECT dmi.dm_id,
                       SUM(COALESCE($cc, 0)) AS cur,
                       SUM(COALESCE($ap, 0)) AS plan,
                       SUM(COALESCE($dd, 0)) AS excess
                FROM debit_memo_items dmi
                WHERE 1=1 $item_where
                GROUP BY dmi.dm_id
            ) t
            INNER JOIN debit_memos dm ON dm.dm_id = t.dm_id
            INNER JOIN account_emails ae ON ae.account_number = TRIM(dm.account_number)
            WHERE 1=1 $where
            ORDER BY $co_expr ASC, ae.group_name ASC, ae.department ASC, ae.account_number ASC";

    return rp_all($conn, $sql, $params);
}

// string | array -> clean list of unique, non-empty strings
function rp_rcp_arr($v) {
    if (!is_array($v)) { $v = ($v === '' || $v === null) ? array() : array($v); }
    $o = array();
    foreach ($v as $x) { $x = trim((string)$x); if ($x !== '') $o[$x] = $x; }
    return array_values($o);
}

function rp_rcp_split_emails($s) {
    $out = array();
    foreach (preg_split('/[;,\s]+/', trim((string)$s), -1, PREG_SPLIT_NO_EMPTY) as $e) {
        if (filter_var($e, FILTER_VALIDATE_EMAIL)) { $out[strtolower($e)] = $e; }
    }
    return array_values($out);
}

function rp_rcp_coverage(array $f) {
    $a = isset($f['start_date']) ? $f['start_date'] : '';
    $b = isset($f['end_date']) ? $f['end_date'] : '';
    if ($a !== '' && $b !== '') return rp_date($a) . ' to ' . rp_date($b);
    if ($a !== '') return 'From ' . rp_date($a);
    if ($b !== '') return 'Up to ' . rp_date($b);
    return 'As of current billing';
}

// Account rows get their President(s) / BU Admin scopes from the Companies and Groups & Departments mapping
// (done after the cache, so a change in the mapping shows up immediately).
function rp_rcp_org_enrich($conn, array $rows) {
    static $ready = false;
    org_set_pdo($conn);
    if (!$ready) { org_ensure_tables($conn); $ready = true; }
    org_maps(true);
    foreach ($rows as &$a) {
        $co = isset($a['company_name']) ? $a['company_name'] : '';
        $a['org_pres']  = org_presidents_of($co);
        $a['bu_scopes'] = org_scopes($co, isset($a['group_name']) ? $a['group_name'] : '', isset($a['department']) ? $a['department'] : '');
    }
    unset($a);
    return $rows;
}

function rp_rcp_label_part($v, $none) {
    $v = trim((string)$v);
    return $v === '' ? $none : $v;
}

// President targets ('group')  = one per COMPANY  (all Presidents of the company)
// BU Admin targets  ('dept')   = one per BU Admin SCOPE: a department, a group (all its departments) or the whole company.
//                                A BU Admin sees everything under the level where he/she is set.
function rp_rcp_targets(array $accounts, $type) {
    $t = array();
    $init = function ($key, $label, $level, $co, $gr, $dp) {
        return array('key' => $key, 'label' => $label, 'level' => $level, 'company' => $co, 'group' => $gr, 'dept' => $dp,
                     'to' => array(), 'names' => array(), 'accounts' => array(), 'cur' => 0.0, 'plan' => 0.0, 'excess' => 0.0);
    };
    $add = function (&$t, $key, $a) {
        $t[$key]['accounts'][] = $a;
        $t[$key]['cur']    += (float)$a['cur'];
        $t[$key]['plan']   += (float)$a['plan'];
        $t[$key]['excess'] += (float)$a['excess'];
    };

    foreach ($accounts as $a) {
        $co = rp_rcp_label_part(isset($a['company_name']) ? $a['company_name'] : '', '(No company)');
        $gr = rp_rcp_label_part($a['group_name'], '(No group)');
        $dp = rp_rcp_label_part($a['department'], '(No department)');

        if ($type === 'group') {
            $key = strtolower($co);
            if (!isset($t[$key])) $t[$key] = $init($key, $co, 'company', $co, '', '');
            if (!empty($a['org_pres'])) {
                foreach ($a['org_pres'] as $p) {
                    foreach (rp_rcp_split_emails($p['email']) as $e) { $t[$key]['to'][strtolower($e)] = $e; }
                    $nm = $p['name'] !== '' ? $p['name'] : $p['email'];
                    $t[$key]['names'][$nm] = true;
                }
            } else {   // nothing mapped for this company yet: old per-account President
                foreach (rp_rcp_split_emails(isset($a['president_email']) ? $a['president_email'] : '') as $e) { $t[$key]['to'][strtolower($e)] = $e; }
                $nm = trim((string)(isset($a['president_name']) ? $a['president_name'] : ''));
                if ($nm !== '') $t[$key]['names'][$nm] = true;
            }
            $add($t, $key, $a);
            continue;
        }

        // ---- BU Admin scopes ----
        $scopes = isset($a['bu_scopes']) ? $a['bu_scopes'] : array();
        if (empty($scopes)) {
            $legacy = array();
            foreach (array('bu_head_email', 'coord_email') as $c) {
                foreach (rp_rcp_split_emails(isset($a[$c]) ? $a[$c] : '') as $e) { $legacy[strtolower($e)] = $e; }
            }
            if (!empty($legacy)) {          // not mapped yet, but typed on the account (old way)
                $key = 'legacy|' . $dp;
                if (!isset($t[$key])) $t[$key] = $init($key, $dp . ' (old per-account BU Admin)', 'legacy', $co, $gr, $dp);
                foreach ($legacy as $k => $e) { $t[$key]['to'][$k] = $e; }
                foreach (array('bu_head_name', 'coord_name') as $c) {
                    $nm = trim((string)(isset($a[$c]) ? $a[$c] : ''));
                    if ($nm !== '') $t[$key]['names'][$nm] = true;
                }
            } else {
                $key = 'none';
                if (!isset($t[$key])) $t[$key] = $init($key, '(No BU Admin mapped)', 'none', '', '', '');
            }
            $add($t, $key, $a);
            continue;
        }
        foreach ($scopes as $sc) {
            $key = $sc['key'];
            if (!isset($t[$key])) {
                if ($sc['level'] === 'department')   { $t[$key] = $init($key, $co . ' / ' . $gr . ' / ' . $dp, 'department', $co, $gr, $dp); }
                elseif ($sc['level'] === 'group')    { $t[$key] = $init($key, $co . ' / ' . $gr . ' (all departments)', 'group', $co, $gr, ''); }
                else                                 { $t[$key] = $init($key, $co . ' (all groups & departments)', 'company', $co, '', ''); }
            }
            foreach ($sc['admins'] as $p) {
                foreach (rp_rcp_split_emails($p['email']) as $e) { $t[$key]['to'][strtolower($e)] = $e; }
                $nm = $p['name'] !== '' ? $p['name'] : $p['email'];
                $t[$key]['names'][$nm] = true;
            }
            $add($t, $key, $a);
        }
    }
    foreach ($t as $k => $v) { $t[$k]['to'] = array_values($v['to']); }

    if ($type === 'group') {
        ksort($t, SORT_NATURAL | SORT_FLAG_CASE);
    } else {
        $rank = array('company' => 0, 'group' => 1, 'department' => 2, 'legacy' => 3, 'none' => 4);
        uasort($t, function ($x, $y) use ($rank) {
            $a = strtolower($x['company']); $b = strtolower($y['company']);
            if ($a !== $b) return strnatcmp($a, $b);
            if ($rank[$x['level']] !== $rank[$y['level']]) return $rank[$x['level']] - $rank[$y['level']];
            $c = strnatcmp(strtolower($x['group'] . '|' . $x['dept']), strtolower($y['group'] . '|' . $y['dept']));
            return $c !== 0 ? $c : strnatcmp($x['label'], $y['label']);
        });
    }
    return $t;
}

function rp_rcp_build($type, array $target, $coverage) {
    if ($type === 'group') {      // President: one row per Group of the company
        $by = array();
        foreach ($target['accounts'] as $a) {
            $g = rp_rcp_label_part($a['group_name'], '(No group)');
            if (!isset($by[$g])) {
                $by[$g] = array('name' => $g, 'identifier' => '', 'current_charges' => 0, 'approved_plan' => 0, 'excess' => 0);
            }
            $by[$g]['current_charges'] += (float)$a['cur'];
            $by[$g]['approved_plan']   += (float)$a['plan'];
            $by[$g]['excess']          += (float)$a['excess'];
        }
        return getPresidentEmailTemplate($target['label'], array_values($by), $coverage, '', 'Group');
    }

    $rows = array();
    foreach ($target['accounts'] as $a) {
        $ident = trim((string)$a['employee_id']) !== '' ? $a['employee_id'] : (trim((string)$a['mobile_number']) !== '' ? $a['mobile_number'] : $a['account_number']);
        $nm = trim((string)$a['full_name']) !== '' ? $a['full_name'] : '(no name on file)';
        $rows[] = array(
            'name'            => $nm,
            'identifier'      => $ident,
            'current_charges' => (float)$a['cur'],
            'approved_plan'   => (float)$a['plan'],
            'excess'          => (float)$a['excess'],
        );
    }
    return getBuAdminEmailTemplate($target['label'], $rows, $coverage, '');
}

// -------------------------------------------------------------------------
// COMPANY > GROUP > DEPARTMENT TREE (rows + Subtotals + Grand Total) - used by the page, the Excel download and the attachments
// -------------------------------------------------------------------------
function rp_rcp_node_add(array &$n, array $a) {
    $n['n']++;
    $n['cur']    += (float)$a['cur'];
    $n['plan']   += (float)$a['plan'];
    $n['excess'] += (float)$a['excess'];
}
function rp_rcp_node_new() { return array('n' => 0, 'cur' => 0.0, 'plan' => 0.0, 'excess' => 0.0); }

function rp_rcp_tree(array $accounts) {
    $tree = array(); $cl = array(); $gl = array(); $dl = array();
    foreach ($accounts as $a) {
        // "Bounty Plus Inc." and "BOUNTY PLUS INC." are the same company: keep the first spelling seen
        $c0 = rp_rcp_label_part(isset($a['company_name']) ? $a['company_name'] : '', '(No company)'); $ck = strtolower($c0);
        $g0 = rp_rcp_label_part($a['group_name'], '(No group)');                                       $gk = strtolower($g0);
        $d0 = rp_rcp_label_part($a['department'], '(No department)');                                 $dk = strtolower($d0);
        if (!isset($cl[$ck])) $cl[$ck] = $c0;
        if (!isset($gl[$ck][$gk])) $gl[$ck][$gk] = $g0;
        if (!isset($dl[$ck][$gk][$dk])) $dl[$ck][$gk][$dk] = $d0;
        $c = $cl[$ck]; $g = $gl[$ck][$gk]; $d = $dl[$ck][$gk][$dk];
        if (!isset($tree[$c])) $tree[$c] = array('t' => rp_rcp_node_new(), 'groups' => array());
        if (!isset($tree[$c]['groups'][$g])) $tree[$c]['groups'][$g] = array('t' => rp_rcp_node_new(), 'depts' => array());
        if (!isset($tree[$c]['groups'][$g]['depts'][$d])) $tree[$c]['groups'][$g]['depts'][$d] = array('t' => rp_rcp_node_new(), 'accounts' => array());
        rp_rcp_node_add($tree[$c]['t'], $a);
        rp_rcp_node_add($tree[$c]['groups'][$g]['t'], $a);
        rp_rcp_node_add($tree[$c]['groups'][$g]['depts'][$d]['t'], $a);
        $tree[$c]['groups'][$g]['depts'][$d]['accounts'][] = $a;
    }
    uksort($tree, 'strnatcasecmp');
    foreach ($tree as $c => $co) {
        uksort($tree[$c]['groups'], 'strnatcasecmp');
        foreach ($tree[$c]['groups'] as $g => $gr) { uksort($tree[$c]['groups'][$g]['depts'], 'strnatcasecmp'); }
    }
    return $tree;
}

/**
 * Flat list of lines:  t = row | sub_d | sub_g | sub_c | total
 * $mode 'account' : one row per account (Subtotal Department after its accounts)
 * $mode 'dept'    : one row per department
 * $full           : true  = Subtotal Department / Group / Company are always shown
 *                   false = only where they add something (used for the email attachments)
 * Grand Total: "GRAND TOTAL" when there is more than one company, else "TOTAL".
 */
function rp_rcp_tree_lines(array $tree, $mode = 'account', $full = true) {
    $lines = array();
    $G = rp_rcp_node_new();
    $n_co = count($tree);
    $line = function ($t, $c, $g, $d, $label, array $n, $acct = null) {
        return array('t' => $t, 'c' => $c, 'g' => $g, 'd' => $d, 'label' => $label, 'acct' => $acct,
                     'n' => $n['n'], 'cur' => $n['cur'], 'plan' => $n['plan'], 'excess' => $n['excess']);
    };
    foreach ($tree as $c => $co) {
        $n_gr = count($co['groups']);
        foreach ($co['groups'] as $g => $gr) {
            $n_dp = count($gr['depts']);
            foreach ($gr['depts'] as $d => $dp) {
                if ($mode === 'account') {
                    foreach ($dp['accounts'] as $a) {
                        $one = rp_rcp_node_new(); rp_rcp_node_add($one, $a);
                        $lines[] = $line('row', $c, $g, $d, '', $one, $a);
                    }
                    if ($full || $n_dp > 1) $lines[] = $line('sub_d', $c, $g, $d, 'SUBTOTAL DEPARTMENT - ' . $d, $dp['t']);
                } else {
                    $lines[] = $line('row', $c, $g, $d, $d, $dp['t']);
                }
            }
            if ($full || $n_dp > 1 || $n_gr > 1) $lines[] = $line('sub_g', $c, $g, '', 'SUBTOTAL GROUP - ' . $g, $gr['t']);
        }
        if ($full || $n_co > 1) $lines[] = $line('sub_c', $c, '', '', 'SUBTOTAL COMPANY - ' . $c, $co['t']);
        $G['n'] += $co['t']['n']; $G['cur'] += $co['t']['cur']; $G['plan'] += $co['t']['plan']; $G['excess'] += $co['t']['excess'];
    }
    if ($G['n'] > 0) $lines[] = $line('total', '', '', '', ($n_co > 1 ? 'GRAND TOTAL - ALL COMPANIES' : 'TOTAL'), $G);
    return $lines;
}

// -------------------------------------------------------------------------
// PDF SUMMARY REPORT (President: may Group  |  BU Admin / Coordinator: walang Group)
// -------------------------------------------------------------------------

// Hanapin / i-load ang FPDF (ito rin ang ginagamit ng pdf_generator.php sa list_dm)
function rp_rcp_load_fpdf() {
    if (class_exists('FPDF')) return true;
    if (is_file(__DIR__ . '/pdf_generator.php')) {
        try { require_once __DIR__ . '/pdf_generator.php'; } catch (Throwable $e) { error_log('rcp fpdf: ' . $e->getMessage()); }
        if (class_exists('FPDF')) return true;
    }
    foreach (array('/fpdf/fpdf.php', '/fpdf.php', '/lib/fpdf/fpdf.php', '/libs/fpdf/fpdf.php', '/vendor/setasign/fpdf/fpdf.php') as $rel) {
        if (is_file(__DIR__ . $rel)) {
            require_once __DIR__ . $rel;
            if (class_exists('FPDF')) return true;
        }
    }
    if (is_file(__DIR__ . '/vendor/autoload.php')) { require_once __DIR__ . '/vendor/autoload.php'; }
    return class_exists('FPDF');
}

// FPDF uses Windows-1252: i-convert ang UTF-8 (hal. ñ) at putulin kung masyadong mahaba
function rp_rcp_pdf_txt($s, $max = 0) {
    $s = (string)$s;
    $t = function_exists('iconv') ? @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $s) : false;
    if ($t === false) { $t = preg_replace('/[^\x20-\x7E]/', '?', $s); }
    if ($max > 0 && strlen($t) > $max) { $t = substr($t, 0, $max - 1) . '.'; }
    return $t;
}

function rp_rcp_summary_title($type, array $target) {
    return array(
        $type === 'group' ? 'EXCESS CHARGES REPORT - PRESIDENT' : 'EXCESS CHARGES REPORT - BU ADMIN',
        ($type === 'group' ? 'Company: ' : 'BU Admin scope: ') . $target['label'],
    );
}

function rp_rcp_generate_summary_pdf($type, array $target, $coverage) {
    if (!rp_rcp_load_fpdf()) return null;

    // key, heading, width (mm), align, max characters
    $cols = array(
        array('group_name',     'Group',                38, 'L', 22),
        array('department',     'Department',           42, 'L', 25),
        array('employee_id',    'Employee ID',          20, 'L', 11),
        array('full_name',      'Employee Name',        45, 'L', 27),
        array('account_number', 'Account Number',       28, 'L', 15),
        array('mobile_number',  'Mobile Number',        25, 'L', 14),
        array('plan',           'Approved Plan',        25, 'R', 0),
        array('cur',            'Current Charges',      26, 'R', 0),
        array('excess',         'Excess Charges',       28, 'R', 0),
    );
    $titles = rp_rcp_summary_title($type, $target);

    $pdf = new FPDF('L', 'mm', 'A4');
    $pdf->SetMargins(10, 10, 10);
    $pdf->SetAutoPageBreak(false);
    $pdf->AddPage();

    $pdf->SetFont('Arial', 'B', 15);
    $pdf->SetTextColor(15, 118, 110);
    $pdf->Cell(0, 8, $titles[0], 0, 1, 'C');
    $pdf->SetFont('Arial', '', 9);
    $pdf->SetTextColor(80, 80, 80);
    $pdf->Cell(0, 5, rp_rcp_pdf_txt($titles[1] . '   |   Coverage: ' . $coverage), 0, 1, 'C');
    $pdf->Cell(0, 5, 'Generated: ' . date('M d, Y g:i A'), 0, 1, 'C');
    $pdf->Ln(3);

    $draw_header = function () use ($pdf, $cols) {
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->SetFillColor(230, 241, 239);
        $pdf->SetTextColor(11, 90, 84);
        foreach ($cols as $c) { $pdf->Cell($c[2], 7, $c[1], 1, 0, $c[3], true); }
        $pdf->Ln();
        $pdf->SetFont('Arial', '', 8);
        $pdf->SetTextColor(30, 30, 30);
    };
    $draw_header();

    $label_w = 0;
    foreach ($cols as $c) { if ($c[3] === 'L') $label_w += $c[2]; }
    $w_plan = 25; $w_cur = 26; $w_ex = 28;

    $lines = rp_rcp_tree_lines(rp_rcp_tree($target['accounts']), 'account', false);
    foreach ($lines as $ln) {
        if ($pdf->GetY() > 188) { $pdf->AddPage(); $draw_header(); }
        if ($ln['t'] === 'row') {
            $a = $ln['acct'];
            foreach ($cols as $c) {
                $v = isset($a[$c[0]]) ? $a[$c[0]] : '';
                $txt = ($c[3] === 'R') ? number_format((float)$v, 2) : rp_rcp_pdf_txt($v, $c[4]);
                $pdf->Cell($c[2], 6, $txt, 1, 0, $c[3]);
            }
            $pdf->Ln();
            continue;
        }
        // Subtotal / Total line
        $shade = ($ln['t'] === 'total') ? array(214, 232, 229) : (($ln['t'] === 'sub_c') ? array(232, 238, 246) : array(245, 245, 245));
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->SetFillColor($shade[0], $shade[1], $shade[2]);
        $pdf->Cell($label_w, 7, rp_rcp_pdf_txt($ln['label'] . '  (' . number_format($ln['n']) . ' accounts)', 110), 1, 0, 'R', true);
        $pdf->Cell($w_plan, 7, number_format($ln['plan'], 2), 1, 0, 'R', true);
        $pdf->Cell($w_cur, 7, number_format($ln['cur'], 2), 1, 0, 'R', true);
        $pdf->Cell($w_ex, 7, number_format($ln['excess'], 2), 1, 0, 'R', true);
        $pdf->Ln();
        $pdf->SetFont('Arial', '', 8);
    }

    $tmp = tempnam(sys_get_temp_dir(), 'sum_pdf_');
    $pdf->Output('F', $tmp);

    return array('path' => $tmp, 'name' => rp_rcp_summary_name($type, $target));
}

function rp_rcp_summary_name($type, array $target, $fmt = 'pdf') {
    $clean = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $target['label']);
    $clean = substr(trim($clean, '_'), 0, 80);
    return ($type === 'group' ? 'President_Summary_' : 'BU_Admin_Summary_') . $clean . ($fmt === 'excel' ? '.xls' : '.pdf');
}

// Summary attachment in the chosen format: 'pdf' | 'excel'
function rp_rcp_generate_summary($type, array $target, $coverage, $fmt = 'pdf') {
    if ($fmt === 'excel') return rp_rcp_generate_summary_excel($type, $target, $coverage);
    return rp_rcp_generate_summary_pdf($type, $target, $coverage);
}

// -------------------------------------------------------------------------
// EMPLOYEE EMAILS (isang email = isang account, kapareho ng list_dm)
// -------------------------------------------------------------------------
function rp_rcp_type($v) {
    return ($v === 'dept' || $v === 'emp') ? $v : 'group';
}

function rp_rcp_emp_index(array $accounts) {
    $m = array();
    foreach ($accounts as $a) { $m[(string)$a['dm_id']] = $a; }
    return $m;
}

// active + has email   -> employee email (CC: Other Personnel)
// active + no email    -> BU Admin (nearest mapped: department, group, company), else President   (CC: Other Personnel)
// resigned             -> BU Admin (nearest mapped), else President   (CC: Other Personnel only)
function rp_rcp_emp_recipients(array $a) {
    $g = function ($k) use ($a) { return isset($a[$k]) ? $a[$k] : ''; };
    $emp  = rp_rcp_split_emails($g('employee_email'));
    $oth  = rp_rcp_split_emails($g('other_cc'));
    $resigned = strtolower(trim((string)$g('employee_status'))) === 'resigned';

    // BU Admin: nearest scope from the Groups & Departments mapping; the old per-account columns only when nothing is mapped
    $bu = array();
    if (!empty($a['bu_scopes'])) {
        foreach ($a['bu_scopes'][0]['admins'] as $r) {
            foreach (rp_rcp_split_emails($r['email']) as $e) { $bu[strtolower($e)] = $e; }
        }
    } else {
        foreach (array_merge(rp_rcp_split_emails($g('bu_head_email')), rp_rcp_split_emails($g('coord_email'))) as $e) { $bu[strtolower($e)] = $e; }
    }
    $bu = array_values($bu);

    // President(s): Companies mapping, else the old per-account President
    $pres = array();
    if (!empty($a['org_pres'])) {
        foreach ($a['org_pres'] as $r) {
            foreach (rp_rcp_split_emails($r['email']) as $e) { $pres[strtolower($e)] = $e; }
        }
    } else {
        foreach (rp_rcp_split_emails($g('president_email')) as $e) { $pres[strtolower($e)] = $e; }
    }
    $pres = array_values($pres);

    if ($resigned) {
        $to = !empty($bu) ? $bu : $pres;
        $cc = $oth;
    } else {
        $to = !empty($emp) ? $emp : (!empty($bu) ? $bu : $pres);
        $cc = $oth;
    }
    $seen = array();
    foreach ($to as $e) { $seen[strtolower($e)] = true; }
    $cc_clean = array();
    foreach ($cc as $e) {
        if (isset($seen[strtolower($e)])) continue;
        $seen[strtolower($e)] = true;
        $cc_clean[] = $e;
    }
    return array('to' => $to, 'cc' => $cc_clean);
}

function rp_rcp_emp_target(array $a) {
    $name = trim((string)$a['full_name']);
    $rcp = rp_rcp_emp_recipients($a);
    return array(
        'key' => (string)$a['dm_id'], 'label' => ($name !== '' ? $name : 'Account') . ' (' . $a['account_number'] . ')',
        'to' => $rcp['to'], 'cc' => $rcp['cc'], 'names' => array(), 'accounts' => array($a),
        'cur' => (float)$a['cur'], 'plan' => (float)$a['plan'], 'excess' => (float)$a['excess'],
    );
}

// Standard employee email (kapareho ng list_dm)
function rp_rcp_emp_build(array $a, $coverage) {
    return getEmailTemplate(
        $a['account_number'], isset($a['company_name']) ? $a['company_name'] : '', $a['full_name'], $a['employee_id'], $a['mobile_number'],
        $coverage, number_format((float)$a['plan'], 2), number_format((float)$a['cur'], 2), number_format((float)$a['excess'], 2), ''
    );
}

// SOA files na tugma sa bawat debit memo (set-based: isang query para sa lahat). Returns dm_id => array of array(filename, file_link)
function rp_rcp_soa_files($conn, array $dm_ids, array $pf) {
    $map = array();
    if (empty($dm_ids)) return $map;
    $in = implode(',', array_fill(0, count($dm_ids), '?'));
    $params = $dm_ids;
    $range = '';
    if (!empty($pf['start_date'])) { $range .= " AND dmi.coverage_start >= ?"; $params[] = $pf['start_date']; }
    if (!empty($pf['end_date']))   { $range .= " AND dmi.coverage_start <= ?"; $params[] = $pf['end_date']; }
    try {
        $rows = rp_all($conn, "SELECT DISTINCT dm.dm_id, pdf.filename, pdf.file_link
                               FROM debit_memo_items dmi
                               JOIN debit_memos dm ON dm.dm_id = dmi.dm_id
                               JOIN pdf_extracted_details pdf ON pdf.account_number = dm.account_number
                               WHERE dm.dm_id IN ($in) $range
                                 AND pdf.filename IS NOT NULL AND pdf.filename <> ''
                                 AND ABS(DATEDIFF(dmi.coverage_end, STR_TO_DATE(SUBSTRING_INDEX(pdf.billing_period, ' - ', -1), '%Y-%m-%d'))) <= 5
                                 AND (
                                     pdf.mobile_number IS NULL OR pdf.mobile_number = '' OR pdf.mobile_number = 'N/A'
                                     OR RIGHT(REGEXP_REPLACE(pdf.mobile_number, '[^0-9]', ''), 10) = RIGHT(REGEXP_REPLACE(dmi.mobile_number, '[^0-9]', ''), 10)
                                 )", $params);
        foreach ($rows as $r) {
            $map[(int)$r['dm_id']][] = array('filename' => $r['filename'], 'file_link' => $r['file_link']);
        }
    } catch (Throwable $e) {
        error_log('rcp soa files: ' . $e->getMessage());
    }
    return $map;
}

// Kunin ang SOA PDF (local uploads folder muna, saka Google Drive) - kapareho ng send_bulk_email.php
function rp_rcp_soa_path($filename, $conn) {
    $filename = basename($filename);
    $temp = sys_get_temp_dir() . '/' . md5($filename) . '.pdf';
    if (file_exists($temp) && filesize($temp) > 100) return $temp;

    try {
        $st = $conn->prepare("SELECT file_path, file_link FROM pdf_extracted_details WHERE filename = ? LIMIT 1");
        $st->execute(array($filename));
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return '';
    }
    if (!$row) return '';

    if (!empty($row['file_path'])) {
        $local = __DIR__ . '/uploads/' . $row['file_path'] . '/' . $filename;
        if (file_exists($local) && filesize($local) > 100) {
            @copy($local, $temp);
            if (file_exists($temp) && filesize($temp) > 100) return $temp;
        }
    }

    $link = isset($row['file_link']) ? $row['file_link'] : '';
    $id = '';
    if (preg_match('/\/d\/([a-zA-Z0-9_-]+)/', $link, $m)) $id = $m[1];
    elseif (preg_match('/[?&]id=([a-zA-Z0-9_-]+)/', $link, $m)) $id = $m[1];
    if ($id !== '') {
        $ctx = stream_context_create(array(
            'http' => array('method' => 'GET', 'header' => "User-Agent: Mozilla/5.0\r\n", 'follow_location' => 1, 'max_redirects' => 5),
            'ssl'  => array('verify_peer' => false, 'verify_peer_name' => false),
        ));
        $resp = @file_get_contents('https://drive.google.com/uc?export=download&id=' . $id, false, $ctx);
        if ($resp !== false && preg_match('/confirm=([a-zA-Z0-9_\-]+)/', $resp, $mm) && (stripos($resp, 'confirm=') !== false || stripos($resp, 'download-warning') !== false)) {
            $resp = @file_get_contents('https://drive.google.com/uc?export=download&confirm=' . $mm[1] . '&id=' . $id, false, $ctx);
        }
        if (!empty($resp) && strlen($resp) > 500 && stripos($resp, '<html') === false) {
            file_put_contents($temp, $resp);
            if (file_exists($temp) && filesize($temp) > 100) return $temp;
        }
    }
    return '';
}

// I-save ang bawat ipinadalang email sa dispatch_logs (gumagana kahit hindi pa na-ALTER ang table)
function rp_rcp_log_dispatch($conn, array $item) {
    static $cols = null;
    try {
        if ($cols === null) {
            $cols = array();
            $st = $conn->query("DESCRIBE dispatch_logs");
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) { $cols[strtolower($r['Field'])] = true; }
        }
        $cut = function ($s, $n) { $s = (string)$s; return strlen($s) > $n ? substr($s, 0, $n) : $s; };
        $data = array(
            'status'          => $item['status'],
            'email_type'      => $item['etype'],
            'dispatch_date'   => $item['date'],
            'account_number'  => $cut($item['account'], 50),
            'group_name'      => $cut($item['group'], 150),
            'department'      => $cut($item['department'], 150),
            'mobile_number'   => $cut($item['mobile'], 30),
            'recipient_email' => $cut($item['to'], 255),
            'cc_emails'       => $cut($item['cc'], 500),
            'billing_period'  => $cut($item['coverage'], 100),
            'accounts_count'  => (int)$item['accounts'],
            'total_charge'    => (float)$item['excess'],
            'total_current'   => (float)$item['current'],
            'filename'        => $item['filename'] !== '' ? $cut($item['filename'], 255) : null,
            'file_link'       => $item['file_link'] !== '' ? $item['file_link'] : null,
            'attachments'     => $item['attachments'],
            'sent_by'         => $cut($item['sent_by'], 100),
            'details'         => $item['details'],
        );
        $names = array(); $marks = array(); $vals = array();
        foreach ($data as $k => $v) {
            if (!isset($cols[$k])) continue;   // column not added yet
            $names[] = '`' . $k . '`'; $marks[] = '?'; $vals[] = $v;
        }
        if (empty($names)) return;
        $st = $conn->prepare('INSERT INTO dispatch_logs (' . implode(', ', $names) . ') VALUES (' . implode(', ', $marks) . ')');
        $st->execute($vals);
    } catch (Throwable $e) {
        error_log('rcp log dispatch: ' . $e->getMessage());
    }
}

// Debit Memo PDF ng bawat account (kapareho ng list_dm.php)
function rp_rcp_dm_pdfs($conn, array $accounts, array $f) {
    $files = array();
    if (!is_file(__DIR__ . '/pdf_generator.php')) return $files;
    require_once __DIR__ . '/pdf_generator.php';
    if (!function_exists('createDebitMemoPDF')) return $files;

    $done = array();
    foreach ($accounts as $a) {
        $dm_id = (int)$a['dm_id'];
        if ($dm_id <= 0 || isset($done[$dm_id])) continue;
        $done[$dm_id] = true;
        try {
            $res = createDebitMemoPDF($dm_id, $conn, array(),
                isset($f['start_date']) ? $f['start_date'] : '', isset($f['end_date']) ? $f['end_date'] : '');
            if (is_array($res) && count($res) == 2) {
                $tmp = tempnam(sys_get_temp_dir(), 'dm_pdf_');
                $res[0]->Output('F', $tmp);
                $files[] = array('path' => $tmp, 'name' => 'Debit_Memo_' . $res[1] . '.pdf');
            }
        } catch (Throwable $e) {
            error_log('reports recipients DM pdf ' . $dm_id . ': ' . $e->getMessage());
        }
    }
    return $files;
}

// Debit Memo attachment of each account in the chosen format ('pdf' | 'excel'); same data as the list_dm export
function rp_rcp_dm_files($conn, array $accounts, array $f, $fmt = 'pdf') {
    if ($fmt !== 'excel') return rp_rcp_dm_pdfs($conn, $accounts, $f);
    $files = array();
    if (!is_file(__DIR__ . '/excel_generator.php')) return $files;
    require_once __DIR__ . '/excel_generator.php';
    if (!function_exists('buildDebitMemoExcelXml')) return $files;

    $done = array();
    foreach ($accounts as $a) {
        $dm_id = (int)$a['dm_id'];
        if ($dm_id <= 0 || isset($done[$dm_id])) continue;
        $done[$dm_id] = true;
        try {
            $res = buildDebitMemoExcelXml($dm_id, $conn, null,
                !empty($f['start_date']) ? $f['start_date'] : null, !empty($f['end_date']) ? $f['end_date'] : null, null, 'contain');
            if (empty($res['item_count'])) continue;
            $tmp = tempnam(sys_get_temp_dir(), 'dm_xls_');
            file_put_contents($tmp, $res['xml']);
            $files[] = array('path' => $tmp, 'name' => 'Debit_Memo_' . $res['acc_num'] . '.xls', 'type' => 'application/vnd.ms-excel');
        } catch (Throwable $e) {
            error_log('reports recipients DM excel ' . $dm_id . ': ' . $e->getMessage());
        }
    }
    return $files;
}

function rp_rcp_cleanup(array $files) {
    foreach ($files as $fl) {
        if (!empty($fl['path']) && is_file($fl['path'])) { @unlink($fl['path']); }
    }
}

// -------------------------------------------------------------------------
// SENDING (Includes both Summary PDF & Individual Debit Memos)
// -------------------------------------------------------------------------
function rp_rcp_send(array $to, $subject, $html, array $attachments, array $cc = array()) {
    if (empty($to)) return array(false, 'No valid email address');

    // Same Gmail SMTP login as send_bulk_email.php (list_dm) - see smtp_mailer.php
    if (is_file(__DIR__ . '/smtp_mailer.php')) {
        require_once __DIR__ . '/smtp_mailer.php';
        if (function_exists('rp_smtp_send')) {
            return rp_smtp_send($to, $subject, $html, $attachments, $cc);
        }
    }

    $from      = defined('MAIL_FROM') ? MAIL_FROM : 'no-reply@' . (isset($_SERVER['HTTP_HOST']) ? preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST']) : 'localhost');
    $from_name = defined('MAIL_FROM_NAME') ? MAIL_FROM_NAME : 'IT Telco Admin Team';

    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer') && file_exists($autoload)) {
        require_once $autoload;
    }

    if (class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
        try {
            $m = new \PHPMailer\PHPMailer\PHPMailer(true);
            $m->CharSet = 'UTF-8';
            if (defined('SMTP_HOST')) {
                $m->isSMTP();
                $m->Host = SMTP_HOST;
                $m->Port = defined('SMTP_PORT') ? SMTP_PORT : 587;
                if (defined('SMTP_USER')) {
                    $m->SMTPAuth = true;
                    $m->Username = SMTP_USER;
                    $m->Password = defined('SMTP_PASS') ? SMTP_PASS : '';
                }
                if (defined('SMTP_SECURE')) { $m->SMTPSecure = SMTP_SECURE; }
            }
            $m->setFrom($from, $from_name);
            foreach ($to as $addr) { $m->addAddress($addr); }
            foreach ($cc as $addr) { $m->addCC($addr); }
            $m->Subject = $subject;
            $m->isHTML(true);
            $m->Body = $html;
            $m->AltBody = trim(strip_tags(str_replace(array('<br>', '</tr>', '</p>'), "\n", $html)));
            foreach ($attachments as $att) {
                if (!empty($att['path']) && is_file($att['path'])) {
                    $m->addAttachment($att['path'], $att['name']);
                }
            }
            $m->send();
            return array(true, 'Sent');
        } catch (\Exception $e) {
            return array(false, $e->getMessage());
        }
    }

    $boundary = md5(uniqid('', true));
    $headers  = 'From: ' . $from_name . ' <' . $from . ">\r\n";
    if (!empty($cc)) { $headers .= 'Cc: ' . implode(', ', $cc) . "\r\n"; }
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= 'Content-Type: multipart/mixed; boundary="' . $boundary . '"';

    $msg  = '--' . $boundary . "\r\n";
    $msg .= "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n";
    $msg .= chunk_split(base64_encode($html)) . "\r\n";
    foreach ($attachments as $att) {
        if (!empty($att['path']) && is_file($att['path'])) {
            $msg .= '--' . $boundary . "\r\n";
            $msg .= 'Content-Type: ' . (!empty($att['type']) ? $att['type'] : (preg_match('/\.xls$/i', $att['name']) ? 'application/vnd.ms-excel' : 'application/pdf')) . '; name="' . $att['name'] . "\"\r\n";
            $msg .= "Content-Transfer-Encoding: base64\r\n";
            $msg .= 'Content-Disposition: attachment; filename="' . $att['name'] . "\"\r\n\r\n";
            $msg .= chunk_split(base64_encode(file_get_contents($att['path']))) . "\r\n";
        }
    }
    $msg .= '--' . $boundary . '--';

    $ok = @mail(implode(',', $to), '=?UTF-8?B?' . base64_encode($subject) . '?=', $msg, $headers);
    return $ok ? array(true, 'Sent') : array(false, 'mail() could not send the message');
}

// -------------------------------------------------------------------------
// ADMIN DISPATCH REPORT (kapareho ng list_dm): Total Processed / Successful / Failed + CSV attachment
// -------------------------------------------------------------------------
function rp_rcp_send_admin_report($conn, array $items) {
    $success = 0; $failed = 0;
    foreach ($items as $it) { if ($it['status'] === 'SUCCESS') $success++; else $failed++; }
    $total = count($items);
    $res = array('ok' => false, 'message' => '', 'recipients' => array(), 'total' => $total, 'success' => $success, 'failed' => $failed);

    // recipients: admins (email_report) + the user who sent
    $recipients = array();
    try {
        $st = $conn->prepare("SELECT DISTINCT recipient_email FROM email_report WHERE report_type = ?");
        $st->execute(array('statement_dispatch'));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!empty($r['recipient_email'])) $recipients[] = trim($r['recipient_email']);
        }
        if (!empty($_SESSION['user_email'])) {
            $recipients[] = trim($_SESSION['user_email']);
        } elseif (!empty($_SESSION['username'])) {
            $us = $conn->prepare("SELECT email FROM users WHERE username = ? LIMIT 1");
            $us->execute(array($_SESSION['username']));
            $u = $us->fetch(PDO::FETCH_ASSOC);
            if ($u && !empty($u['email'])) $recipients[] = trim($u['email']);
        }
    } catch (Throwable $e) {
        error_log('rcp admin report recipients: ' . $e->getMessage());
    }
    $valid = array();
    foreach ($recipients as $r) { if (filter_var($r, FILTER_VALIDATE_EMAIL)) $valid[strtolower($r)] = $r; }
    $recipients = array_values($valid);
    if (empty($recipients)) {
        $res['message'] = 'No admin recipients found (email_report / your user email).';
        return $res;
    }

    $now    = date('Y-m-d H:i:s');
    $sender = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : (isset($_SESSION['username']) ? $_SESSION['username'] : 'System Administrator');

    // CSV attachment
    $csv_name = 'BU_Admin_President_Dispatch_Report_' . date('Ymd_His') . '.csv';
    $csv_path = tempnam(sys_get_temp_dir(), 'rcp_csv_');
    $fh = fopen($csv_path, 'w');
    fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, array('Status', 'Date', 'Sent To (Role)', 'Group / Department', 'Recipient Email', 'CC', 'Coverage', 'Accounts', 'Current Charges', 'Excess Charges', 'Attachments', 'Sent By', 'Details'));

    $rows_html = '';
    foreach ($items as $it) {
        fputcsv($fh, array($it['status'], $it['date'], $it['type'], $it['label'], $it['to'], $it['cc'], $it['coverage'],
                           $it['accounts'], number_format((float)$it['current'], 2, '.', ''), number_format((float)$it['excess'], 2, '.', ''),
                           $it['attachments'], $it['sent_by'], $it['details']));

        $ok_row = ($it['status'] === 'SUCCESS');
        $bg = $ok_row ? '#d1fae5' : '#fee2e2';
        $fg = $ok_row ? '#065f46' : '#991b1b';
        $td = "padding: 8px; border: 1px solid #cbd5e1;";
        $rows_html .= "<tr>"
            . "<td style='{$td} text-align: center; font-weight: bold;'><span style='background-color: {$bg}; color: {$fg}; padding: 3px 8px; border-radius: 4px; font-size: 10px; display: inline-block;'>" . et_e($it['status']) . "</span></td>"
            . "<td style='{$td} text-align: center;'>" . et_e($it['date']) . "</td>"
            . "<td style='{$td} text-align: center;'>" . et_e($it['type']) . "</td>"
            . "<td style='{$td} font-weight: bold; color: #1e40af;'>" . et_e($it['label']) . "</td>"
            . "<td style='{$td} word-break: break-all;'>" . et_e($it['to']) . "</td>"
            . "<td style='{$td} text-align: center;'>" . number_format((int)$it['accounts']) . "</td>"
            . "<td style='{$td} text-align: right;'>" . number_format((float)$it['current'], 2) . "</td>"
            . "<td style='{$td} text-align: right; font-weight: bold;'>" . number_format((float)$it['excess'], 2) . "</td>"
            . "<td style='{$td} word-break: break-word; color: " . ($ok_row ? '#475569' : '#991b1b') . ";'>" . et_e($it['details']) . "</td>"
            . "</tr>";
    }
    fclose($fh);

    $th = "padding: 8px; border: 1px solid #cbd5e1;";
    $html = "<!DOCTYPE html><html><head><meta charset='UTF-8'></head>"
        . "<body style='font-family: Arial, sans-serif; font-size: 13px; color: #333333; line-height: 1.5; background-color: #f8fafc; padding: 20px;'>"
        . "<div style='max-width: 900px; margin: 0 auto; background: #ffffff; padding: 24px; border-radius: 12px; border: 1px solid #e2e8f0;'>"
        . "<p style='font-size: 13px; margin-bottom: 8px; color: #475569;'>Here is the summary of the BU Admin &amp; President emails dispatched on <strong>" . et_e($now) . "</strong> by <strong>" . et_e($sender) . "</strong>.</p>"
        . "<table style='width: 100%; border-collapse: separate; border-spacing: 12px 0; margin-top: 15px; margin-bottom: 20px;'><tr>"
        . "<td style='width: 33%; padding: 14px; background-color: #eff6ff; border: 1px solid #bfdbfe; text-align: center; border-radius: 8px;'><div style='font-size: 11px; color: #1e40af; font-weight: bold; text-transform: uppercase;'>TOTAL PROCESSED</div><div style='font-size: 24px; color: #1e3a8a; font-weight: bold; margin-top: 4px;'>{$total}</div></td>"
        . "<td style='width: 33%; padding: 14px; background-color: #ecfdf5; border: 1px solid #a7f3d0; text-align: center; border-radius: 8px;'><div style='font-size: 11px; color: #047857; font-weight: bold; text-transform: uppercase;'>SUCCESSFUL</div><div style='font-size: 24px; color: #065f46; font-weight: bold; margin-top: 4px;'>{$success}</div></td>"
        . "<td style='width: 33%; padding: 14px; background-color: #fef2f2; border: 1px solid #fecaca; text-align: center; border-radius: 8px;'><div style='font-size: 11px; color: #b91c1c; font-weight: bold; text-transform: uppercase;'>FAILED</div><div style='font-size: 24px; color: #991b1b; font-weight: bold; margin-top: 4px;'>{$failed}</div></td>"
        . "</tr></table>"
        . "<h3 style='font-size: 14px; color: #1e293b; margin-bottom: 10px; font-weight: bold;'>Dispatch Details Breakdown</h3>"
        . "<table border='0' cellpadding='0' cellspacing='0' style='border-collapse: collapse; width: 100%; font-size: 11px; border: 1px solid #cbd5e1;'>"
        . "<thead><tr style='background-color: #f1f5f9; color: #334155; text-align: center; font-weight: bold;'>"
        . "<th style='{$th}'>Status</th><th style='{$th}'>Date</th><th style='{$th}'>Sent To</th><th style='{$th}'>Group / Department</th><th style='{$th}'>Recipient Email</th>"
        . "<th style='{$th}'>Accounts</th><th style='{$th}'>Current Charges</th><th style='{$th}'>Excess Charges</th><th style='{$th}'>Details</th>"
        . "</tr></thead><tbody>{$rows_html}</tbody></table>"
        . "<p style='margin-top: 15px; font-size: 11px; color: #64748b; font-style: italic;'>Note: the complete summary report is attached as a CSV file for your records.</p>"
        . "</div></body></html>";

    $attach = array(array('path' => $csv_path, 'name' => $csv_name, 'type' => 'text/csv'));
    $sent_to = array();
    $errors  = array();
    foreach ($recipients as $r) {
        list($ok, $msg) = rp_rcp_send(array($r), 'BU Admin & President Dispatch Report - ' . date('Y-m-d'), $html, $attach);
        if ($ok) { $sent_to[] = $r; } else { $errors[] = $r . ' (' . $msg . ')'; }
    }
    if (is_file($csv_path)) @unlink($csv_path);

    $res['recipients'] = $sent_to;
    $res['ok'] = !empty($sent_to);
    $res['message'] = $res['ok'] ? 'Admin report sent.' : ('Admin report failed: ' . implode('; ', $errors));
    return $res;
}

function rp_rcp_clean_filters($src) {
    $pf = array('start_date' => '', 'end_date' => '', 'grp' => '', 'department' => '', 'q' => '',
                'search_by' => 'all', 'excess_only' => '', 'companies' => array(), 'carriers' => array());
    if (!is_array($src)) return $pf;
    foreach (array('start_date', 'end_date') as $k) {
        $v = isset($src[$k]) ? trim((string)$src[$k]) : '';
        $pf[$k] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    }
    foreach (array('grp', 'department', 'q') as $k) {
        $pf[$k] = isset($src[$k]) ? trim((string)$src[$k]) : '';
    }
    $sb = isset($src['search_by']) ? (string)$src['search_by'] : 'all';
    $pf['search_by']   = in_array($sb, array('all', 'account_number', 'name', 'employee_id', 'group', 'department', 'company'), true) ? $sb : 'all';
    $pf['excess_only'] = (!empty($src['excess_only']) && $src['excess_only'] !== '0') ? '1' : '';
    foreach (array('companies', 'carriers') as $k) {
        $pf[$k] = rp_rcp_arr(isset($src[$k]) ? $src[$k] : array());
    }
    return $pf;
}

// AJAX para sa review / send modals (parehong istilo ng list_dm.php). Laging JSON ang sagot.
function rp_rcp_handle_post($conn) {
    if (empty($_GET['rcp_ajax'])) return;
    $what = (string)$_GET['rcp_ajax'];

    ini_set('display_errors', '0');
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');
    while (ob_get_level()) { ob_end_clean(); }
    ob_start();
    header('Content-Type: application/json; charset=utf-8');

    $out = function ($payload) {
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode($payload, (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0) | JSON_PARTIAL_OUTPUT_ON_ERROR);
        exit;
    };
    register_shutdown_function(function () {
        $err = error_get_last();
        if ($err && in_array($err['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
            while (ob_get_level()) { ob_end_clean(); }
            if (!headers_sent()) { header('Content-Type: application/json; charset=utf-8'); }
            echo json_encode(array('status' => 'error', 'message' => 'Server error: ' . $err['message']));
        }
    });
    $csrf_ok = function ($t) {
        return !empty($_SESSION['rcp_csrf']) && hash_equals($_SESSION['rcp_csrf'], (string)$t);
    };

    try {
        // ---------------- REVIEW: build the emails for the checked rows ----------------
        if ($what === 'review') {
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input) || !$csrf_ok(isset($input['csrf']) ? $input['csrf'] : '')) {
                $out(array('status' => 'error', 'message' => 'Session expired. Reload the page and try again.'));
            }
            $type = rp_rcp_type(isset($input['type']) ? $input['type'] : '');
            $keys = (isset($input['keys']) && is_array($input['keys'])) ? array_map('strval', $input['keys']) : array();
            $pf   = rp_rcp_clean_filters(isset($input['filters']) ? $input['filters'] : array());

            $all      = !empty($input['all']);     // every row that has a recipient (Send All)
            $light    = !empty($input['light']);   // no subject / body yet (built when the email is sent or previewed)
            $targets  = ($type === 'emp') ? array() : rp_rcp_targets(rp_rcp_fetch($conn, $pf), $type);
            if ($all && $type !== 'emp') {
                $keys = array();
                foreach ($targets as $k => $tt) { if (!empty($tt['to']) && !empty($tt['accounts'])) $keys[] = (string)$k; }
            }
            $coverage = rp_rcp_coverage($pf);
            $pdf_ok   = rp_rcp_load_fpdf();

            // ----- Employees: one email per account, with Debit Memo / SOA to choose from -----
            if ($type === 'emp') {
                $index = rp_rcp_emp_index(rp_rcp_fetch($conn, $pf));
                if ($all) {
                    $keys = array();
                    foreach ($index as $k => $acc_row) {
                        $rr = rp_rcp_emp_recipients($acc_row);
                        if (!empty($rr['to'])) $keys[] = (string)$k;
                    }
                }
                $ids = array();
                foreach ($keys as $k) { if (ctype_digit($k)) $ids[] = (int)$k; }
                $soa_map = array();
                foreach (array_chunk($ids, 500) as $chunk) {
                    foreach (rp_rcp_soa_files($conn, $chunk, $pf) as $dmk => $sfiles) { $soa_map[$dmk] = $sfiles; }
                }

                $items = array();
                foreach ($keys as $key) {
                    $item = array('key' => $key, 'label' => $key, 'type' => 'emp', 'has_data' => false, 'recipient_email' => '', 'cc_emails' => '',
                                  'subject' => '', 'html_content' => '', 'coverage' => $coverage, 'account_count' => 0, 'excess' => 0,
                                  'names' => '', 'attachments' => array());
                    if (isset($index[$key])) {
                        $a = $index[$key];
                        $t = rp_rcp_emp_target($a);
                        $mail = $light ? array('subject' => '', 'body' => '') : rp_rcp_emp_build($a, $coverage);
                        $att = array(array('kind' => 'dm', 'name' => 'Debit_Memo_' . $a['account_number'] . '.pdf', 'dm_id' => (int)$a['dm_id'], 'checked' => true));
                        $dm = (int)$a['dm_id'];
                        if (isset($soa_map[$dm])) {
                            foreach ($soa_map[$dm] as $s) { $att[] = array('kind' => 'soa', 'name' => $s['filename'], 'dm_id' => 0, 'checked' => true); }
                        }
                        $item['label']           = $t['label'];
                        $item['has_data']        = true;
                        $item['recipient_email'] = implode(', ', $t['to']);
                        $item['cc_emails']       = implode(', ', $t['cc']);
                        $item['subject']         = $mail['subject'];
                        $item['html_content']    = $mail['body'];
                        $item['account_count']   = 1;
                        $item['excess']          = (float)$a['excess'];
                        $item['names']           = trim((string)$a['employee_id']) !== '' ? 'Employee ID ' . $a['employee_id'] : (trim((string)$a['mobile_number']) !== '' ? $a['mobile_number'] : '');
                        $item['attachments']     = $att;
                        $item['light']           = $light;
                    }
                    $items[] = $item;
                }
                $out(array('status' => 'success', 'items' => $items, 'summary_pdf_available' => true));
            }

            $items = array();
            foreach ($keys as $key) {
                $item = array('key' => $key, 'label' => $key, 'type' => $type, 'has_data' => false, 'recipient_email' => '', 'cc_emails' => '',
                              'subject' => '', 'html_content' => '', 'coverage' => $coverage, 'account_count' => 0, 'excess' => 0,
                              'names' => '', 'attachments' => array());
                if (isset($targets[$key])) {
                    $t = $targets[$key];
                    $mail = $light ? array('subject' => '', 'body' => '') : rp_rcp_build($type, $t, $coverage);
                    $att = array(array('kind' => 'summary', 'name' => rp_rcp_summary_name($type, $t), 'dm_id' => 0, 'checked' => $pdf_ok));
                    $seen = array();
                    foreach ($t['accounts'] as $a) {
                        $id = (int)$a['dm_id'];
                        if ($id > 0 && !isset($seen[$id])) {
                            $seen[$id] = true;
                            $att[] = array('kind' => 'dm', 'name' => 'Debit_Memo_' . $a['account_number'] . '.pdf', 'dm_id' => $id, 'checked' => false);
                        }
                    }
                    $item['label']           = $t['label'];
                    $item['has_data']        = !empty($t['accounts']);
                    $item['recipient_email'] = implode(', ', $t['to']);
                    $item['subject']         = $mail['subject'];
                    $item['html_content']    = $mail['body'];
                    $item['account_count']   = count($t['accounts']);
                    $item['excess']          = (float)$t['excess'];
                    $item['names']           = implode(', ', array_keys($t['names']));
                    $item['attachments']     = $att;
                    $item['light']           = $light;
                }
                $items[] = $item;
            }
            $out(array('status' => 'success', 'items' => $items, 'summary_pdf_available' => $pdf_ok));
        }

        // ---------------- SEND: one email per request ----------------
        if ($what === 'send') {
            if (!$csrf_ok(isset($_POST['csrf']) ? $_POST['csrf'] : '')) {
                $out(array('status' => 'error', 'message' => 'Session expired. Reload the page and try again.'));
            }
            $type    = rp_rcp_type(isset($_POST['type']) ? $_POST['type'] : '');
            $key     = isset($_POST['key']) ? (string)$_POST['key'] : '';
            $pf      = rp_rcp_clean_filters($_POST);
            $to      = rp_rcp_split_emails(isset($_POST['to']) ? $_POST['to'] : '');
            $cc      = rp_rcp_split_emails(isset($_POST['cc']) ? $_POST['cc'] : '');
            $subject = isset($_POST['subject']) ? trim((string)$_POST['subject']) : '';
            $html    = isset($_POST['html_content']) ? (string)$_POST['html_content'] : '';
            $fmt     = (isset($_POST['attach_format']) && $_POST['attach_format'] === 'excel') ? 'excel' : 'pdf';   // Summary + Debit Memo attachments

            // a new dispatch starts: forget the previous batch (the admin report is built from this list)
            if (isset($_POST['first']) && $_POST['first'] === '1') { $_SESSION['rcp_batch'] = array(); }

            $item = array(
                'status'      => 'FAILED',
                'date'        => date('Y-m-d H:i:s'),
                'type'        => ($type === 'group') ? 'President' : (($type === 'dept') ? 'BU Admin / Coordinator' : 'Employee'),
                'etype'       => ($type === 'group') ? 'president' : (($type === 'dept') ? 'bu_admin' : 'employee'),
                'account'     => $key,
                'group'       => '',
                'department'  => '',
                'mobile'      => '',
                'filename'    => '',
                'file_link'   => '',
                'label'       => $key,
                'to'          => implode(', ', $to),
                'cc'          => implode(', ', $cc),
                'coverage'    => rp_rcp_coverage($pf),
                'accounts'    => 0,
                'current'     => 0.0,
                'excess'      => 0.0,
                'attachments' => '',
                'sent_by'     => isset($_SESSION['full_name']) ? $_SESSION['full_name'] : (isset($_SESSION['username']) ? $_SESSION['username'] : 'System Administrator'),
                'details'     => '',
            );

            // record the result of this email (for the admin report) and answer the browser
            $finish = function ($ok, $msg) use (&$item, $out, $conn) {
                $item['status']  = $ok ? 'SUCCESS' : 'FAILED';
                $item['details'] = $msg;
                if (!isset($_SESSION['rcp_batch']) || !is_array($_SESSION['rcp_batch'])) { $_SESSION['rcp_batch'] = array(); }
                $_SESSION['rcp_batch'][] = $item;
                rp_rcp_log_dispatch($conn, $item);   // saved in dispatch_logs (Email report)
                $out(array(
                    'status'          => 'success',
                    'success_count'   => $ok ? 1 : 0,
                    'fail_count'      => $ok ? 0 : 1,
                    'success_details' => $ok ? array($item['label'] . ' -> ' . $item['to'] . ($item['attachments'] !== '' ? ' [' . $item['attachments'] . ']' : '') . ($msg !== 'Sent' ? ' - ' . $msg : '')) : array(),
                    'failed_details'  => $ok ? array() : array($item['label'] . ': ' . $msg),
                ));
            };

            if (empty($to)) $finish(false, 'No valid recipient email');

            if ($type === 'emp') {
                $index = rp_rcp_emp_index(rp_rcp_fetch($conn, $pf));
                if (!isset($index[$key])) $finish(false, 'Not found for these filters');
                $acct = $index[$key];
                $t = rp_rcp_emp_target($acct);
                $item['account']    = (string)$acct['account_number'];
                $item['group']      = (string)$acct['group_name'];
                $item['department'] = (string)$acct['department'];
                $item['mobile']     = (string)$acct['mobile_number'];
            } else {
                $targets = rp_rcp_targets(rp_rcp_fetch($conn, $pf), $type);
                if (!isset($targets[$key])) $finish(false, 'Not found for these filters');
                $t = $targets[$key];
                $item['account'] = $t['label'];
                if ($type === 'group') {
                    $item['group'] = $t['label'];
                } else {
                    $item['department'] = $t['label'];
                    $first = reset($t['accounts']);
                    $item['group'] = $first ? (string)$first['group_name'] : '';
                }
            }
            $item['label']    = $t['label'];
            $item['accounts'] = count($t['accounts']);
            $item['current']  = (float)$t['cur'];
            $item['excess']   = (float)$t['excess'];

            // Send All: the subject / body are built here, when the email is sent
            if ($subject === '' || trim($html) === '') {
                $mail = ($type === 'emp') ? rp_rcp_emp_build($acct, rp_rcp_coverage($pf)) : rp_rcp_build($type, $t, rp_rcp_coverage($pf));
                $subject = $mail['subject'];
                $html    = $mail['body'];
            }

            $files = array();
            $notes = array();

            // 1) Summary report (PDF or Excel)
            if (isset($_POST['include_summary']) && $_POST['include_summary'] === '1') {
                $sp = rp_rcp_generate_summary($type, $t, rp_rcp_coverage($pf), $fmt);
                if ($sp) { $files[] = $sp; } else { $notes[] = 'Summary ' . ($fmt === 'excel' ? 'Excel' : 'PDF') . ' skipped' . ($fmt === 'excel' ? '' : ' (FPDF not found)'); }
            }

            // 2) Optional Debit Memo PDFs (the ones that were checked)
            $ids = array();
            foreach (explode(',', isset($_POST['dm_ids']) ? (string)$_POST['dm_ids'] : '') as $i) { $i = (int)$i; if ($i > 0) $ids[$i] = true; }
            if (!empty($ids)) {
                $sel = array();
                foreach ($t['accounts'] as $a) { if (isset($ids[(int)$a['dm_id']])) $sel[] = $a; }
                $files = array_merge($files, rp_rcp_dm_files($conn, $sel, $pf, $fmt));
            }

            // 2b) SOA files that were checked (employees only) - only files that belong to this account
            if ($type === 'emp' && !empty($_POST['soa_files'])) {
                $wanted = json_decode((string)$_POST['soa_files'], true);
                if (is_array($wanted)) {
                    foreach ($wanted as $nm) {
                        $nm = basename((string)$nm);
                        if ($nm === '') continue;
                        $chk = $conn->prepare("SELECT file_link FROM pdf_extracted_details WHERE filename = ? AND account_number = ? LIMIT 1");
                        $chk->execute(array($nm, $item['account']));
                        $own = $chk->fetch(PDO::FETCH_ASSOC);
                        if (!$own) { $notes[] = 'SOA ' . $nm . ' skipped (not this account)'; continue; }
                        $sp = rp_rcp_soa_path($nm, $conn);
                        if ($sp !== '') {
                            $files[] = array('path' => $sp, 'name' => $nm, 'type' => 'application/pdf');
                            if ($item['file_link'] === '' && !empty($own['file_link'])) $item['file_link'] = $own['file_link'];
                        } else {
                            $notes[] = 'SOA ' . $nm . ' could not be downloaded';
                        }
                    }
                }
            }

            // 3) Extra uploaded files
            if (!empty($_FILES['additional_attachments']['name']) && is_array($_FILES['additional_attachments']['name'])) {
                foreach ($_FILES['additional_attachments']['name'] as $n => $name) {
                    if ($_FILES['additional_attachments']['error'][$n] === UPLOAD_ERR_OK) {
                        $tmp = tempnam(sys_get_temp_dir(), 'rcp_up_');
                        if (move_uploaded_file($_FILES['additional_attachments']['tmp_name'][$n], $tmp)) {
                            $files[] = array('path' => $tmp, 'name' => basename($name));
                        }
                    }
                }
            }

            $names = array();
            foreach ($files as $fl) { $names[] = $fl['name']; }
            $item['attachments'] = implode('; ', $names);
            if ($type === 'emp') { $item['filename'] = 'Debit_Memo_' . $item['account'] . '.pdf'; }

            list($ok, $msg) = rp_rcp_send($to, $subject, $html, $files, $cc);
            rp_rcp_cleanup($files);

            $finish($ok, $ok ? ('Sent' . (empty($notes) ? '' : ' - ' . implode('; ', $notes))) : $msg);
        }

        // ---------------- ADMIN REPORT: after everything was sent ----------------
        if ($what === 'admin_report') {
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input) || !$csrf_ok(isset($input['csrf']) ? $input['csrf'] : '')) {
                $out(array('status' => 'error', 'message' => 'Session expired. Reload the page and try again.'));
            }
            $items = (isset($_SESSION['rcp_batch']) && is_array($_SESSION['rcp_batch'])) ? $_SESSION['rcp_batch'] : array();
            unset($_SESSION['rcp_batch']);

            // emails that never reached the server (network error, etc.)
            if (isset($input['client_fails']) && is_array($input['client_fails'])) {
                foreach ($input['client_fails'] as $cf) {
                    $items[] = array(
                        'status' => 'FAILED', 'date' => date('Y-m-d H:i:s'), 'type' => '-',
                        'label' => isset($cf['label']) ? (string)$cf['label'] : '', 'to' => '', 'cc' => '', 'coverage' => '',
                        'accounts' => 0, 'current' => 0.0, 'excess' => 0.0, 'attachments' => '',
                        'sent_by' => isset($_SESSION['full_name']) ? $_SESSION['full_name'] : (isset($_SESSION['username']) ? $_SESSION['username'] : 'System Administrator'),
                        'details' => isset($cf['message']) ? (string)$cf['message'] : 'Request failed',
                    );
                }
            }
            if (empty($items)) $out(array('status' => 'error', 'message' => 'Nothing to report.'));

            $res = rp_rcp_send_admin_report($conn, $items);
            $out(array('status' => $res['ok'] ? 'success' : 'error', 'message' => $res['message'], 'recipients' => $res['recipients'],
                       'total' => $res['total'], 'success' => $res['success'], 'failed' => $res['failed']));
        }

        $out(array('status' => 'error', 'message' => 'Unknown action'));
    } catch (Throwable $e) {
        error_log('reports.php rcp_ajax ' . $what . ': ' . $e->getMessage());
        $out(array('status' => 'error', 'message' => 'Server error: ' . $e->getMessage()));
    }
}

// -------------------------------------------------------------------------
// EXCEL & UI FUNCTIONS
// -------------------------------------------------------------------------
// -------------------------------------------------------------------------
// EXCEL WORKBOOK  (SpreadsheetML .xls)   Sheet 1 "Pivot" = Company > Group > Department summary
//                                        Sheet 2 "Data"  = one clean row per account (no subtotal rows, ready to filter / pivot)
// -------------------------------------------------------------------------
function rp_rcp_workbook_xml(array $meta, array $accounts) {
    $esc = function ($v) {
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$v);
        return htmlspecialchars($v, ENT_QUOTES | ENT_XML1, 'UTF-8');
    };
    $n2   = function ($v) { return number_format((float)$v, 2, '.', ''); };
    $thin = '<Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/></Borders>';
    $style = function ($id, array $o = array()) use ($thin) {
        $al = '<Alignment ss:Vertical="Center"' . (isset($o['h']) ? ' ss:Horizontal="' . $o['h'] . '"' : '') . (isset($o['indent']) ? ' ss:Indent="' . $o['indent'] . '"' : '') . (!empty($o['wrap']) ? ' ss:WrapText="1"' : '') . '/>';
        $fo = '<Font ss:FontName="Calibri"' . (isset($o['size']) ? ' ss:Size="' . $o['size'] . '"' : '') . (!empty($o['bold']) ? ' ss:Bold="1"' : '') . (isset($o['color']) ? ' ss:Color="' . $o['color'] . '"' : '') . '/>';
        $in = isset($o['fill']) ? '<Interior ss:Color="' . $o['fill'] . '" ss:Pattern="Solid"/>' : '';
        $nf = isset($o['fmt']) ? '<NumberFormat ss:Format="' . $o['fmt'] . '"/>' : '';
        return '<Style ss:ID="' . $id . '">' . $al . (empty($o['nob']) ? $thin : '') . $fo . $in . $nf . '</Style>';
    };

    $x  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<?mso-application progid="Excel.Sheet"?>' . "\n";
    $x .= '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet" xmlns:html="http://www.w3.org/TR/REC-html40">';
    $x .= '<Styles>';
    $x .= $style('Title', array('size' => 15, 'bold' => 1, 'color' => '#0F766E', 'nob' => 1));
    $x .= $style('Meta',  array('size' => 10, 'color' => '#475569', 'nob' => 1));
    $x .= $style('Head',  array('h' => 'Center', 'wrap' => 1, 'bold' => 1, 'color' => '#FFFFFF', 'fill' => '#0F766E'));
    $x .= $style('HeadL', array('h' => 'Left', 'bold' => 1, 'color' => '#FFFFFF', 'fill' => '#0F766E'));
    // pivot levels: Company (band) / Group / Department / Grand total
    $x .= $style('Co',  array('bold' => 1, 'color' => '#0B5A54', 'fill' => '#CFE5E1'));
    $x .= $style('CoI', array('bold' => 1, 'color' => '#0B5A54', 'fill' => '#CFE5E1', 'h' => 'Right', 'fmt' => '#,##0'));
    $x .= $style('CoM', array('bold' => 1, 'color' => '#0B5A54', 'fill' => '#CFE5E1', 'h' => 'Right', 'fmt' => '#,##0.00'));
    $x .= $style('Gr',  array('bold' => 1, 'indent' => 1, 'fill' => '#EEF6F5'));
    $x .= $style('GrI', array('bold' => 1, 'fill' => '#EEF6F5', 'h' => 'Right', 'fmt' => '#,##0'));
    $x .= $style('GrM', array('bold' => 1, 'fill' => '#EEF6F5', 'h' => 'Right', 'fmt' => '#,##0.00'));
    $x .= $style('Dp',  array('indent' => 3));
    $x .= $style('DpI', array('h' => 'Right', 'fmt' => '#,##0'));
    $x .= $style('DpM', array('h' => 'Right', 'fmt' => '#,##0.00'));
    $x .= $style('Gt',  array('bold' => 1, 'color' => '#FFFFFF', 'fill' => '#0F172A'));
    $x .= $style('GtI', array('bold' => 1, 'color' => '#FFFFFF', 'fill' => '#0F172A', 'h' => 'Right', 'fmt' => '#,##0'));
    $x .= $style('GtM', array('bold' => 1, 'color' => '#FFFFFF', 'fill' => '#0F172A', 'h' => 'Right', 'fmt' => '#,##0.00'));
    // data sheet
    $x .= $style('Aux',   array('size' => 9, 'color' => '#94A3B8'));
    $x .= $style('Cell',  array());
    $x .= $style('Money', array('h' => 'Right', 'fmt' => '#,##0.00'));
    $x .= '</Styles>';

    // ---------------- Sheet 1: Pivot ----------------
    $tree = rp_rcp_tree($accounts);
    // rows of the pivot (needed for the filter range): company + group + department rows, + grand total
    $n_pivot = 0;
    foreach ($tree as $co_) { $n_pivot++; foreach ($co_['groups'] as $gr_) { $n_pivot++; $n_pivot += count($gr_['depts']); } }
    if ($n_pivot > 0) $n_pivot++;
    $hdr_row = count($meta) + 2;
    $filter = function ($sheet, $r1, $r2, $cols) {
        $rng = 'R' . $r1 . 'C1:R' . $r2 . 'C' . $cols;
        return array('<Names><NamedRange ss:Name="_FilterDatabase" ss:RefersTo="=' . $sheet . '!' . $rng . '" ss:Hidden="1"/></Names>',
                     '<WorksheetOptions xmlns="urn:schemas-microsoft-com:office:excel"><ProtectObjects>False</ProtectObjects><ProtectScenarios>False</ProtectScenarios></WorksheetOptions>'
                     . '<AutoFilter x:Range="' . $rng . '" xmlns="urn:schemas-microsoft-com:office:excel"></AutoFilter>');
    };
    $pf = $filter('Pivot', $hdr_row, $hdr_row + $n_pivot, 9);

    // ---------------- Sheet 1: Summary (flat) ----------------
    // One row per Department and EVERY row carries its Company and Group, so filtering by Company / Group / Department
    // simply works, and the TOTAL row (SUBTOTAL) adds up exactly the rows that are shown.
    $sum_rows = array();
    foreach ($tree as $c => $co) {
        foreach ($co['groups'] as $g => $gr) {
            foreach ($gr['depts'] as $d => $dp) { $sum_rows[] = array($c, $g, $d, $dp['t']); }
        }
    }
    $s_last = max(5, 4 + count($sum_rows));
    $sf = $filter('Summary', 4, 4 + count($sum_rows), 7);
    $g_sum = rp_rcp_node_new();
    foreach ($sum_rows as $sr) { $g_sum['n'] += $sr[3]['n']; $g_sum['plan'] += $sr[3]['plan']; $g_sum['cur'] += $sr[3]['cur']; $g_sum['excess'] += $sr[3]['excess']; }
    $x .= '<Worksheet ss:Name="Summary">' . $sf[0] . '<Table>';
    $x .= '<Column ss:Width="190"/><Column ss:Width="190"/><Column ss:Width="260"/><Column ss:Width="70"/><Column ss:Width="105"/><Column ss:Width="105"/><Column ss:Width="105"/>';
    $x .= '<Row ss:Height="24"><Cell ss:StyleID="Title"><Data ss:Type="String">' . $esc(isset($meta[0]) ? $meta[0] : 'Excess Charges Report') . '</Data></Cell></Row>';
    $x .= '<Row><Cell ss:StyleID="Meta"><Data ss:Type="String">' . $esc('Use the filter arrows in the header row (Company / Group / Department). The TOTAL row follows your filter. Other sheets: "Pivot" = nested view with subtotals, "Data" = one row per account.') . '</Data></Cell></Row>';
    $x .= '<Row ss:Height="22"><Cell ss:StyleID="Gt"><Data ss:Type="String">TOTAL OF THE ROWS SHOWN</Data></Cell><Cell ss:StyleID="Gt"><Data ss:Type="String"></Data></Cell><Cell ss:StyleID="Gt"><Data ss:Type="String"></Data></Cell>'
        . '<Cell ss:StyleID="GtI" ss:Formula="=SUBTOTAL(109,R5C4:R' . $s_last . 'C4)"><Data ss:Type="Number">' . (int)$g_sum['n'] . '</Data></Cell>'
        . '<Cell ss:StyleID="GtM" ss:Formula="=SUBTOTAL(109,R5C5:R' . $s_last . 'C5)"><Data ss:Type="Number">' . $n2($g_sum['plan']) . '</Data></Cell>'
        . '<Cell ss:StyleID="GtM" ss:Formula="=SUBTOTAL(109,R5C6:R' . $s_last . 'C6)"><Data ss:Type="Number">' . $n2($g_sum['cur']) . '</Data></Cell>'
        . '<Cell ss:StyleID="GtM" ss:Formula="=SUBTOTAL(109,R5C7:R' . $s_last . 'C7)"><Data ss:Type="Number">' . $n2($g_sum['excess']) . '</Data></Cell></Row>';
    $x .= '<Row ss:Height="24">';
    foreach (array('Company', 'Group', 'Department', 'Accounts', 'Approved Plan', 'Current Charges', 'Excess Charges') as $h_) {
        $x .= '<Cell ss:StyleID="Head"><Data ss:Type="String">' . $h_ . '</Data></Cell>';
    }
    $x .= '</Row>';
    foreach ($sum_rows as $sr) {
        $x .= '<Row><Cell ss:StyleID="Cell"><Data ss:Type="String">' . $esc($sr[0]) . '</Data></Cell><Cell ss:StyleID="Cell"><Data ss:Type="String">' . $esc($sr[1]) . '</Data></Cell>'
            . '<Cell ss:StyleID="Cell"><Data ss:Type="String">' . $esc($sr[2]) . '</Data></Cell>'
            . '<Cell ss:StyleID="DpI"><Data ss:Type="Number">' . (int)$sr[3]['n'] . '</Data></Cell>'
            . '<Cell ss:StyleID="Money"><Data ss:Type="Number">' . $n2($sr[3]['plan']) . '</Data></Cell>'
            . '<Cell ss:StyleID="Money"><Data ss:Type="Number">' . $n2($sr[3]['cur']) . '</Data></Cell>'
            . '<Cell ss:StyleID="Money"><Data ss:Type="Number">' . $n2($sr[3]['excess']) . '</Data></Cell></Row>';
    }
    $x .= '</Table>' . $sf[1] . '</Worksheet>';
    $x .= '<Worksheet ss:Name="Pivot">' . $pf[0] . '<Table>';
    $x .= '<Column ss:Width="330"/><Column ss:Width="70"/><Column ss:Width="105"/><Column ss:Width="105"/><Column ss:Width="105"/>'
        . '<Column ss:Width="80"/><Column ss:Width="160"/><Column ss:Width="160"/><Column ss:Width="190"/><Column ss:Width="45"/>';
    foreach ($meta as $i => $line) {
        $x .= '<Row' . ($i === 0 ? ' ss:Height="24"' : '') . '><Cell ss:StyleID="' . ($i === 0 ? 'Title' : 'Meta') . '"><Data ss:Type="String">' . $esc($line) . '</Data></Cell></Row>';
    }
    // TOTAL row (above the header, not part of the filter): sums the rows that are still visible after filtering.
    // It adds up the most detailed level that is visible (Department, else Group, else Company) so nothing is counted twice.
    $r1 = $hdr_row + 1; $r2 = $hdr_row + $n_pivot;
    $tot_cell = function ($col, $val, $is_int) use ($r1, $r2, $n2) {
        $vis = "R{$r1}C10:R{$r2}C10"; $lvl = "R{$r1}C6:R{$r2}C6"; $m = "R{$r1}C{$col}:R{$r2}C{$col}";
        $sp = function ($level, $with) use ($vis, $lvl, $m) { return 'SUMPRODUCT(' . $vis . '*(' . $lvl . '="' . $level . '")' . ($with ? '*' . $m : '') . ')'; };
        $f = '=IF(' . $sp('Department', 0) . '>0,' . $sp('Department', 1) . ',IF(' . $sp('Group', 0) . '>0,' . $sp('Group', 1) . ',' . $sp('Company', 1) . '))';
        return '<Cell ss:StyleID="' . ($is_int ? 'GtI' : 'GtM') . '" ss:Formula="' . htmlspecialchars($f, ENT_QUOTES | ENT_XML1, 'UTF-8') . '"><Data ss:Type="Number">' . ($is_int ? (int)$val : $n2($val)) . '</Data></Cell>';
    };
    $g_all = rp_rcp_node_new();
    foreach ($tree as $co_) { $g_all['n'] += $co_['t']['n']; $g_all['plan'] += $co_['t']['plan']; $g_all['cur'] += $co_['t']['cur']; $g_all['excess'] += $co_['t']['excess']; }
    if ($n_pivot > 0) {
        $x .= '<Row ss:Height="22"><Cell ss:StyleID="Gt"><Data ss:Type="String">TOTAL OF THE ROWS SHOWN (changes when you filter)</Data></Cell>'
            . $tot_cell(2, $g_all['n'], true) . $tot_cell(3, $g_all['plan'], false) . $tot_cell(4, $g_all['cur'], false) . $tot_cell(5, $g_all['excess'], false) . '</Row>';
    } else {
        $x .= '<Row/>';
    }
    $x .= '<Row ss:Height="24"><Cell ss:StyleID="HeadL"><Data ss:Type="String">Company / Group / Department</Data></Cell>'
        . '<Cell ss:StyleID="Head"><Data ss:Type="String">Accounts</Data></Cell><Cell ss:StyleID="Head"><Data ss:Type="String">Approved Plan</Data></Cell>'
        . '<Cell ss:StyleID="Head"><Data ss:Type="String">Current Charges</Data></Cell><Cell ss:StyleID="Head"><Data ss:Type="String">Excess Charges</Data></Cell>'
        . '<Cell ss:StyleID="Head"><Data ss:Type="String">Level</Data></Cell><Cell ss:StyleID="Head"><Data ss:Type="String">Company</Data></Cell>'
        . '<Cell ss:StyleID="Head"><Data ss:Type="String">Group</Data></Cell><Cell ss:StyleID="Head"><Data ss:Type="String">Department</Data></Cell>'
        . '<Cell ss:StyleID="Aux"><Data ss:Type="String">Shown</Data></Cell></Row>';
    // columns F-I (Level / Company / Group / Department) are the filter keys: use the arrows in the header row to filter the pivot
    $prow = function ($p, $label, array $n, $lvl, $c, $g, $d) use (&$x, $esc, $n2) {
        $x .= '<Row><Cell ss:StyleID="' . $p . '"><Data ss:Type="String">' . $esc($label) . '</Data></Cell>'
            . '<Cell ss:StyleID="' . $p . 'I"><Data ss:Type="Number">' . (int)$n['n'] . '</Data></Cell>'
            . '<Cell ss:StyleID="' . $p . 'M"><Data ss:Type="Number">' . $n2($n['plan']) . '</Data></Cell>'
            . '<Cell ss:StyleID="' . $p . 'M"><Data ss:Type="Number">' . $n2($n['cur']) . '</Data></Cell>'
            . '<Cell ss:StyleID="' . $p . 'M"><Data ss:Type="Number">' . $n2($n['excess']) . '</Data></Cell>'
            . '<Cell ss:StyleID="Aux"><Data ss:Type="String">' . $esc($lvl) . '</Data></Cell>'
            . '<Cell ss:StyleID="Aux"><Data ss:Type="String">' . $esc($c) . '</Data></Cell>'
            . '<Cell ss:StyleID="Aux"><Data ss:Type="String">' . $esc($g) . '</Data></Cell>'
            . '<Cell ss:StyleID="Aux"><Data ss:Type="String">' . $esc($d) . '</Data></Cell>'
            . '<Cell ss:StyleID="Aux" ss:Formula="=SUBTOTAL(103,RC1)"><Data ss:Type="Number">1</Data></Cell></Row>';   // 1 = row visible, 0 = hidden by the filter
    };
    $grand = rp_rcp_node_new();
    foreach ($tree as $c => $co) {
        $prow('Co', $c, $co['t'], 'Company', $c, '', '');
        foreach ($co['groups'] as $g => $gr) {
            $prow('Gr', $g, $gr['t'], 'Group', $c, $g, '');
            foreach ($gr['depts'] as $d => $dp) { $prow('Dp', $d, $dp['t'], 'Department', $c, $g, $d); }
        }
        $grand['n'] += $co['t']['n']; $grand['plan'] += $co['t']['plan']; $grand['cur'] += $co['t']['cur']; $grand['excess'] += $co['t']['excess'];
    }
    if ($grand['n'] > 0) $prow('Gt', count($tree) > 1 ? 'GRAND TOTAL - ALL COMPANIES' : 'GRAND TOTAL', $grand, 'Total', '', '', '');
    $x .= '</Table>' . $pf[1] . '</Worksheet>';

    // ---------------- Sheet 2: Data ----------------
    $cols = array(
        array('Company', 170), array('Group', 170), array('Department', 210), array('Account Type', 90), array('Account Number', 105),
        array('Employee Name', 200), array('Employee ID', 80), array('Mobile Number', 100),
        array('Approved Plan', 95, 1), array('Current Charges', 95, 1), array('Excess Charges', 95, 1),
        array('President(s)', 200), array('BU Admin (nearest)', 200),
    );
    $names = function ($rows) {
        $o = array();
        foreach ($rows as $r) { $o[] = ($r['name'] !== '' ? $r['name'] : $r['email']); }
        return implode(', ', $o);
    };
    $df = $filter('Data', 2, 2 + count($accounts), count($cols));
    $x .= '<Worksheet ss:Name="Data">' . $df[0] . '<Table>';
    foreach ($cols as $c) { $x .= '<Column ss:Width="' . $c[1] . '"/>'; }
    // TOTAL row (above the header): follows the filter
    $last = max(3, 2 + count($accounts));
    $x .= '<Row ss:Height="22">';
    foreach ($cols as $i => $col) {
        if ($i === 0)      { $x .= '<Cell ss:StyleID="Gt"><Data ss:Type="String">TOTAL OF THE ROWS SHOWN</Data></Cell>'; }
        elseif ($i === 4)  { $x .= '<Cell ss:StyleID="GtI" ss:Formula="=SUBTOTAL(103,R3C5:R' . $last . 'C5)"><Data ss:Type="Number">' . count($accounts) . '</Data></Cell>'; }
        elseif (!empty($col[2])) {
            $tot = 0.0;
            foreach ($accounts as $a) { $tot += (float)($i === 8 ? $a['plan'] : ($i === 9 ? $a['cur'] : $a['excess'])); }
            $x .= '<Cell ss:StyleID="GtM" ss:Formula="=SUBTOTAL(109,R3C' . ($i + 1) . ':R' . $last . 'C' . ($i + 1) . ')"><Data ss:Type="Number">' . $n2($tot) . '</Data></Cell>';
        }
        else               { $x .= '<Cell ss:StyleID="Gt"><Data ss:Type="String"></Data></Cell>'; }
    }
    $x .= '</Row>';
    $x .= '<Row ss:Height="24">';
    foreach ($cols as $c) { $x .= '<Cell ss:StyleID="Head"><Data ss:Type="String">' . $esc($c[0]) . '</Data></Cell>'; }
    $x .= '</Row>';
    foreach ($tree as $c => $co) {
        foreach ($co['groups'] as $g => $gr) {
            foreach ($gr['depts'] as $d => $dp) {
                foreach ($dp['accounts'] as $a) {
                    $vals = array(
                        $c, $g, $d, isset($a['account_type']) ? $a['account_type'] : '', $a['account_number'],
                        $a['full_name'], $a['employee_id'], $a['mobile_number'],
                        (float)$a['plan'], (float)$a['cur'], (float)$a['excess'],
                        !empty($a['org_pres']) ? $names($a['org_pres']) : '',
                        !empty($a['bu_scopes']) ? $names($a['bu_scopes'][0]['admins']) : '',
                    );
                    $x .= '<Row>';
                    foreach ($cols as $i => $col) {
                        if (!empty($col[2])) { $x .= '<Cell ss:StyleID="Money"><Data ss:Type="Number">' . $n2($vals[$i]) . '</Data></Cell>'; }
                        else                 { $x .= '<Cell ss:StyleID="Cell"><Data ss:Type="String">' . $esc($vals[$i]) . '</Data></Cell>'; }
                    }
                    $x .= '</Row>';
                }
            }
        }
    }
    $x .= '</Table>' . $df[1] . '</Worksheet></Workbook>';
    return $x;
}

function rp_rcp_export(array $accounts, array $f, $role) {
    $list = function ($v) { $v = rp_rcp_arr($v); return !empty($v) ? implode(', ', $v) : 'All'; };
    $meta = array(
        'Excess Charges Report',
        'Company: ' . $list(isset($f['companies']) ? $f['companies'] : array()) . '   |   Group: ' . ($f['grp'] !== '' ? $f['grp'] : 'All') . '   |   Department: ' . ($f['department'] !== '' ? $f['department'] : 'All'),
        'Telco / Carrier: ' . $list(isset($f['carriers']) ? $f['carriers'] : array()) . '   |   Only with excess charges (PHP 1.00 up): ' . (!empty($f['excess_only']) ? 'Yes' : 'No'),
        'Coverage: ' . (($f['start_date'] !== '' || $f['end_date'] !== '') ? ($f['start_date'] . ' to ' . $f['end_date']) : 'Any date'),
        'Sheets: "Summary" = per Department (filter by Company / Group / Department, the TOTAL follows the filter), "Pivot" = nested Company > Group > Department with subtotals, "Data" = one row per account.',
    );
    $xml = rp_rcp_workbook_xml($meta, $accounts);

    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="Excess_Charges_Report_' . date('Y-m-d_His') . '.xls"');
    header('Pragma: no-cache');
    header('Expires: 0');
    echo $xml;
    exit;
}

// Same workbook as an e-mail attachment (President / BU Admin summary)
function rp_rcp_generate_summary_excel($type, array $target, $coverage) {
    $titles = rp_rcp_summary_title($type, $target);
    $meta = array($titles[0], $titles[1], 'Coverage: ' . $coverage, 'Generated: ' . date('M d, Y g:i A'), 'Sheets: "Summary" (filterable), "Pivot" (nested with subtotals), "Data" (one row per account).');
    $tmp = tempnam(sys_get_temp_dir(), 'sum_xls_');
    file_put_contents($tmp, rp_rcp_workbook_xml($meta, $target['accounts']));
    return array('path' => $tmp, 'name' => rp_rcp_summary_name($type, $target, 'excel'), 'type' => 'application/vnd.ms-excel');
}

function rp_rcp_flash_html() {
    if (empty($_SESSION['rcp_flash'])) return '';
    $fl = $_SESSION['rcp_flash'];
    unset($_SESSION['rcp_flash']);
    $style = $fl['ok'] ? 'background:#d7efe3;color:#0b5a3f;' : '';
    return '<div class="rp-alert" role="status" style="' . $style . '">' . rp_e($fl['text']) . '</div>';
}

function rp_rcp_filter_css() {
    return '<style>
.rcpf-bar{grid-column:1/-1;display:flex;flex-wrap:wrap;align-items:center;gap:.5rem}
.rcpf-in{height:2.4rem;padding:0 .7rem;border:1px solid var(--line);border-radius:10px;background:#fff;font:inherit;font-size:.8125rem;font-weight:500;color:var(--ink)}
.rcpf-q{flex:1;min-width:12rem;max-width:22rem}
.rcpf-dd{position:relative}
.rcpf-btn{height:2.4rem;padding:0 .9rem;border:1px solid var(--line);border-radius:10px;background:#fff;font:inherit;font-size:.8125rem;font-weight:700;color:var(--ink);cursor:pointer;display:inline-flex;align-items:center;gap:.4rem}
.rcpf-btn:hover{background:#f1f5f9}
.rcpf-badge{background:#0f766e;color:#fff;border-radius:999px;font-size:.65rem;padding:.05rem .45rem}
.rcpf-menu{position:absolute;left:0;top:calc(100% + .4rem);width:22rem;max-width:90vw;max-height:78vh;overflow:auto;background:#fff;border:1px solid var(--line);border-radius:14px;box-shadow:0 18px 40px rgba(15,23,42,.18);padding:1rem;z-index:60;display:flex;flex-direction:column;gap:1rem}
.rcpf-menu[hidden]{display:none}
.rcpf-sec>b{display:block;font-size:.62rem;letter-spacing:.06em;text-transform:uppercase;color:#94a3b8;border-bottom:1px solid var(--line);padding-bottom:.25rem;margin-bottom:.4rem}
.rcpf-two{display:grid;grid-template-columns:1fr 1fr;gap:.5rem}
.rcpf-two input{height:2.2rem;padding:0 .5rem;border:1px solid var(--line);border-radius:8px;font:inherit;font-size:.8rem;width:100%}
.rcpf-list{max-height:9rem;overflow:auto;display:grid;gap:.1rem}
.rcpf-chk{display:flex;align-items:center;gap:.5rem;font-size:.78rem;font-weight:500;padding:.2rem .3rem;border-radius:6px;cursor:pointer}
.rcpf-chk:hover{background:#f8fafc}
.rcpf-chk span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.rcpf-none{font-size:.75rem;color:#94a3b8;margin:0}
.rcpf-exc{background:#ecfdf5;border:1px solid #a7f3d0;border-radius:10px;padding:.55rem .7rem}
.rcpf-apply{height:2.3rem;border:0;border-radius:10px;background:#0f172a;color:#fff;font:inherit;font-size:.8rem;font-weight:700;cursor:pointer;width:100%}
.rcpf-search{height:2.4rem;padding:0 1.1rem;border:0;border-radius:10px;background:#0f766e;color:#fff;font:inherit;font-size:.8125rem;font-weight:700;cursor:pointer}
.rcpf-reset{height:2.4rem;width:2.4rem;display:inline-flex;align-items:center;justify-content:center;border:1px solid var(--line);border-radius:10px;background:#fff;color:var(--ink);text-decoration:none}
</style>';
}
function rp_rcp_filter_js() {
    return '<script>
function rcpfToggle(e){e.preventDefault();e.stopPropagation();var m=document.getElementById("rcpfMenu");if(m)m.hidden=!m.hidden;}
document.addEventListener("click",function(e){var m=document.getElementById("rcpfMenu");if(m&&!m.hidden&&!e.target.closest(".rcpf-dd"))m.hidden=true;});
</script>';
}

// Debit Masterfile: search + Filters dropdown (same look as the BU Admin & President tab)
function rp_mf_filters(array $f, array $opt) {
    $g   = function ($k) use ($f) { return isset($f[$k]) ? $f[$k] : ''; };
    $sb  = $g('mf_search_by') !== '' ? $g('mf_search_by') : 'all';
    $sel = array(
        'mf_companies' => rp_rcp_arr($g('mf_companies')), 'mf_carriers' => rp_rcp_arr($g('mf_carriers')),
        'mf_types' => rp_rcp_arr($g('mf_types')),
    );
    $active = 0;
    foreach ($sel as $v) { if (!empty($v)) $active++; }

    $fields = array('all' => 'All Fields', 'account_number' => 'Account Number', 'mobile_number' => 'Mobile Number', 'company' => 'Company');
    $checks = function ($name, array $all, array $selected) {
        if (empty($all)) return '<p class="rcpf-none">None found.</p>';
        $h = '';
        foreach ($all as $v) {
            $h .= '<label class="rcpf-chk"><input type="checkbox" name="' . $name . '[]" value="' . rp_e($v) . '"' . (in_array($v, $selected, true) ? ' checked' : '') . '><span title="' . rp_e($v) . '">' . rp_e($v) . '</span></label>';
        }
        return $h;
    };

    $h  = rp_rcp_filter_css();
    $h .= '<div class="rcpf-bar">';
    $h .= '<select name="mf_search_by" class="rcpf-in" aria-label="Search field">';
    foreach ($fields as $k => $lbl) { $h .= '<option value="' . $k . '"' . ($sb === $k ? ' selected' : '') . '>' . rp_e($lbl) . '</option>'; }
    $h .= '</select>';
    $h .= '<input type="search" name="q" value="' . rp_e($g('q')) . '" class="rcpf-in rcpf-q" placeholder="Search keyword...">';

    $h .= '<div class="rcpf-dd"><button type="button" class="rcpf-btn" onclick="rcpfToggle(event)"><i class="las la-filter" aria-hidden="true"></i> Filters'
        . ($active ? ' <span class="rcpf-badge">' . $active . '</span>' : '') . ' <i class="las la-angle-down" aria-hidden="true"></i></button>';
    $h .= '<div id="rcpfMenu" class="rcpf-menu" hidden>';
    $h .= '<div class="rcpf-sec"><b>Coverage date</b><div class="rcpf-two">'
        . '<input type="date" name="start_date" value="' . rp_e($g('start_date')) . '" aria-label="From date">'
        . '<input type="date" name="end_date" value="' . rp_e($g('end_date')) . '" aria-label="To date"></div></div>';
    $h .= '<div class="rcpf-sec"><b>Account type</b><div class="rcpf-list">' . $checks('mf_types', $opt['account_types'], $sel['mf_types']) . '</div></div>';
    $h .= '<div class="rcpf-sec"><b>Company / Branch</b><div class="rcpf-list">' . $checks('mf_companies', $opt['companies'], $sel['mf_companies']) . '</div></div>';
    $h .= '<div class="rcpf-sec"><b>Carrier / Telco</b><div class="rcpf-list">' . $checks('mf_carriers', $opt['carriers'], $sel['mf_carriers']) . '</div></div>';
    $h .= '<button type="submit" name="action" value="view" class="rcpf-apply">Apply Filters</button>';
    $h .= '</div></div>';

    $h .= '<button type="submit" name="action" value="view" class="rcpf-search">Search</button>';
    $h .= '<a href="reports.php?report=masterfile" class="rcpf-reset" title="Reset all filters"><i class="las la-redo-alt" aria-hidden="true"></i></a>';
    $h .= '<span style="flex:1"></span>';
    $h .= '<button type="submit" name="action" value="export" class="rp-btn rp-btn-export"><i class="las la-file-excel" aria-hidden="true"></i> Download Excel</button>';
    $h .= '</div>';
    $h .= rp_rcp_filter_js();
    return $h;
}

function rp_rcp_filters(array $f, array $groups, array $departments = array(), array $companies = array(), array $carriers = array()) {
    $g   = function ($k) use ($f) { return isset($f[$k]) ? $f[$k] : ''; };
    $sb  = $g('search_by') !== '' ? $g('search_by') : 'all';
    $sel_c = rp_rcp_arr($g('companies'));
    $sel_t = rp_rcp_arr($g('carriers'));

    $active = 0;
    if ($g('grp') !== '') $active++;
    if ($g('department') !== '') $active++;
    if (!empty($sel_c)) $active++;
    if (!empty($sel_t)) $active++;
    if ($g('excess_only')) $active++;

    $fields = array('all' => 'All Fields', 'account_number' => 'Account Number', 'name' => 'Employee Name', 'employee_id' => 'Employee ID',
                    'group' => 'Group', 'department' => 'Department', 'company' => 'Company');

    $checks = function ($name, array $all, array $selected) {
        if (empty($all)) return '<p class="rcpf-none">None found.</p>';
        $h = '';
        foreach ($all as $v) {
            $h .= '<label class="rcpf-chk"><input type="checkbox" name="' . $name . '[]" value="' . rp_e($v) . '"' . (in_array($v, $selected, true) ? ' checked' : '') . '><span title="' . rp_e($v) . '">' . rp_e($v) . '</span></label>';
        }
        return $h;
    };

    $h  = rp_rcp_filter_css();

    $h .= '<div class="rcpf-bar">';
    $h .= '<select name="search_by" class="rcpf-in" aria-label="Search field">';
    foreach ($fields as $k => $lbl) { $h .= '<option value="' . $k . '"' . ($sb === $k ? ' selected' : '') . '>' . rp_e($lbl) . '</option>'; }
    $h .= '</select>';
    $h .= '<input type="search" name="q" value="' . rp_e($g('q')) . '" class="rcpf-in rcpf-q" placeholder="Search keyword...">';

    $h .= '<div class="rcpf-dd">';
    $h .= '<button type="button" class="rcpf-btn" onclick="rcpfToggle(event)"><i class="las la-filter" aria-hidden="true"></i> Filters'
        . ($active ? ' <span class="rcpf-badge">' . $active . '</span>' : '') . ' <i class="las la-angle-down" aria-hidden="true"></i></button>';
    $h .= '<div id="rcpfMenu" class="rcpf-menu" hidden>';

    $h .= '<div class="rcpf-sec"><b>Coverage date</b><div class="rcpf-two">'
        . '<input type="date" name="start_date" value="' . rp_e($g('start_date')) . '" aria-label="From date">'
        . '<input type="date" name="end_date" value="' . rp_e($g('end_date')) . '" aria-label="To date"></div></div>';

    $h .= '<div class="rcpf-exc"><input type="hidden" name="excess_set" value="1"><label class="rcpf-chk" style="padding:0"><input type="checkbox" name="excess_only" value="1"' . ($g('excess_only') ? ' checked' : '') . '>'
        . '<span style="font-weight:700;color:#065f46;white-space:normal">With excess charges only (hide below &#8369;1.00)</span></label></div>';

    $h .= '<div class="rcpf-sec"><b>Group</b>' . rp_select('grp', '', rp_opts($groups), $g('grp'), 'All groups') . '</div>';
    $h .= '<div class="rcpf-sec"><b>Department</b>' . rp_select('department', '', rp_opts($departments), $g('department'), 'All departments') . '</div>';
    $h .= '<div class="rcpf-sec"><b>Company</b><div class="rcpf-list">' . $checks('companies', $companies, $sel_c) . '</div></div>';
    $h .= '<div class="rcpf-sec"><b>Telco / Carrier (incl. Other)</b><div class="rcpf-list">' . $checks('carriers', $carriers, $sel_t) . '</div></div>';

    $h .= '<button type="submit" name="action" value="view" class="rcpf-apply">Apply Filters</button>';
    $h .= '</div></div>';

    $h .= '<button type="submit" name="action" value="view" class="rcpf-search">Search</button>';
    $h .= '<a href="reports.php?report=recipients" class="rcpf-reset" title="Reset all filters"><i class="las la-redo-alt" aria-hidden="true"></i></a>';
    $h .= '<span style="flex:1"></span>';
    $h .= '<button type="submit" name="action" value="export" class="rp-btn rp-btn-export"><i class="las la-file-excel" aria-hidden="true"></i> Download Excel</button>';
    $h .= '</div>';

    $h .= rp_rcp_filter_js();
    return $h;
}

function rp_rcp_tile($label, $value, $cls = '') {
    return '<div class="rp-stat"><dt>' . rp_e($label) . '</dt><dd class="' . $cls . '">' . $value . '</dd></div>';
}

function rp_rcp_stats(array $s) {
    $h  = '<section class="rp-panel" aria-label="Summary"><dl class="rp-stats">';
    $h .= rp_rcp_tile('Accounts with charges', number_format((int)$s['accounts']));
    $h .= rp_rcp_tile('Current charges', rp_e(rp_money($s['current_total'])));
    $h .= rp_rcp_tile('Excess charges', rp_e(rp_money($s['excess_total'])));
    return $h . '</dl></section>';
}

function rp_rcp_overview(array $chart, array $s, $role) { return ''; }

function rp_rcp_names($names) {
    return !empty($names) ? rp_e(implode(', ', array_keys($names))) : '—';
}

// Company > Group > Department report on the page (Department rows, Subtotal per Group and per Company, Grand Total)
function rp_rcp_tree_table(array $accounts, array $f) {
    $h  = '<section class="rp-panel rp-card" style="margin-bottom:1.5rem;">';
    $h .= '<h3>Report by Company &gt; Group &gt; Department</h3>';
    if (!$accounts) return $h . '<p class="rp-muted">No accounts match the filters.</p></section>';

    $lines = rp_rcp_tree_lines(rp_rcp_tree($accounts), 'dept', true);
    $h .= '<div class="rp-scroll" style="max-height:560px;overflow:auto;"><table class="rp-tbl"><thead><tr>';
    $h .= '<th>Company</th><th>Group</th><th>Department</th><th class="r">Accounts</th><th class="r">Approved Plan</th><th class="r">Current charges</th><th class="r">Excess charges</th>';
    $h .= '</tr></thead><tbody>';
    foreach ($lines as $ln) {
        $nums = '<td class="r">' . number_format($ln['n']) . '</td><td class="r">₱ ' . number_format($ln['plan'], 2) . '</td><td class="r">₱ ' . number_format($ln['cur'], 2) . '</td><td class="r strong">₱ ' . number_format($ln['excess'], 2) . '</td>';
        if ($ln['t'] === 'row') {
            $h .= '<tr><td>' . rp_e($ln['c']) . '</td><td>' . rp_e($ln['g']) . '</td><td class="strong">' . rp_e($ln['d']) . '</td>' . $nums . '</tr>';
        } else {
            $bg = ($ln['t'] === 'total') ? '#d6e8e5' : (($ln['t'] === 'sub_c') ? '#e8eef6' : '#f1f5f9');
            $h .= '<tr style="background:' . $bg . ';font-weight:700;"><td colspan="3" class="strong">' . rp_e($ln['label']) . '</td>' . $nums . '</tr>';
        }
    }
    $h .= '</tbody></table></div></section>';
    return $h;
}

function rp_rcp_table($type, array $targets, array $f) {
    $is_group = ($type === 'group');
    $title    = $is_group ? 'Presidents (by Company)' : 'BU Admins (by Department / Group / Company)';
    $send_lbl = $is_group ? 'Email Presidents (selected)' : 'Email BU Admins (selected)';
    $cls      = $is_group ? 'rcp-chk-group' : 'rcp-chk-dept';
    $noun     = $is_group ? 'company' : 'BU Admin';
    $ncols    = $is_group ? 8 : 9;
    $lv_chip  = array('company' => 'Whole company', 'group' => 'Group', 'department' => 'Department', 'legacy' => 'Old (per account)', 'none' => 'Not mapped');

    $h  = '<section class="rp-panel rp-card"' . ($is_group ? '' : ' style="margin-top:1.5rem;"') . '>';
    $h .= '<h3>' . $title . '</h3>';
    if (!$is_group) {
        $h .= '<p class="rp-muted" style="margin:0 0 .75rem;">A BU Admin sees everything under the level where he/she is set (Department, Group = all its departments, or the Whole company). '
            . 'Because these scopes overlap, there is no grand total here &mdash; see the Company &gt; Group &gt; Department report above.</p>';
    }
    $h .= '<div class="rp-scroll"><table class="rp-tbl"><thead><tr>';
    $h .= '<th style="width:2.5rem;"><input type="checkbox" aria-label="Select all" onclick="rcpToggle(this, \'' . $cls . '\')"></th>';
    if ($is_group) { $h .= '<th>Company</th><th>President(s)</th>'; }
    else           { $h .= '<th>Level</th><th>Company / Group / Department</th><th>BU Admin(s)</th>'; }
    $h .= '<th>Send to</th>';
    $h .= '<th class="r">Accounts</th><th class="r">Total current charges</th><th class="r">Excess charges</th><th>Actions</th>';
    $h .= '</tr></thead><tbody>';

    foreach ($targets as $key => $v) {
        $to_email = implode(', ', $v['to']);
        $jkey = rp_e(json_encode((string)$key, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));

        $h .= '<tr>';
        $h .= '<td>' . (empty($v['to']) ? '' : '<input type="checkbox" class="' . $cls . '" value="' . rp_e($key) . '">') . '</td>';
        if (!$is_group) {
            $lv = isset($v['level']) ? $v['level'] : '';
            $h .= '<td><span class="rp-chip">' . rp_e(isset($lv_chip[$lv]) ? $lv_chip[$lv] : $lv) . '</span></td>';
        }
        $h .= '<td class="strong">' . rp_e($v['label']) . '</td>';
        $h .= '<td>' . rp_rcp_names($v['names']) . '</td>';
        $h .= '<td class="clip" title="' . rp_e($to_email) . '">'
            . (empty($v['to']) ? '<span class="rp-chip rp-chip-bad">No email</span>' : rp_e($to_email)) . '</td>';
        $h .= '<td class="r">' . number_format(count($v['accounts'])) . '</td>';
        $h .= '<td class="r">₱ ' . number_format($v['cur'], 2) . '</td>';
        $h .= '<td class="r strong">₱ ' . number_format($v['excess'], 2) . '</td>';
        $h .= '<td>' . (empty($v['to']) ? '' : '<button type="button" class="rp-btn" style="height:2rem;padding:0 .8rem;" onclick="rcpPreviewRow(\'' . $type . '\', ' . $jkey . ')">Preview &amp; Send</button>') . '</td>';
        $h .= '</tr>';
    }
    if (!$targets) { $h .= '<tr><td colspan="' . $ncols . '">No ' . $noun . ' totals found.</td></tr>'; }
    $h .= '</tbody>';
    if ($targets && $is_group) {     // Presidents split the accounts per company, so the grand total is exact
        $gn = 0; $gc = 0.0; $ge = 0.0;
        foreach ($targets as $v) { $gn += count($v['accounts']); $gc += (float)$v['cur']; $ge += (float)$v['excess']; }
        $h .= '<tfoot><tr style="background:#f1f5f9;font-weight:700;">'
            . '<td></td><td colspan="3" class="strong">GRAND TOTAL - ALL COMPANIES (' . number_format(count($targets)) . ')</td>'
            . '<td class="r strong">' . number_format($gn) . '</td>'
            . '<td class="r strong">₱ ' . number_format($gc, 2) . '</td>'
            . '<td class="r strong">₱ ' . number_format($ge, 2) . '</td><td></td></tr></tfoot>';
    }
    $h .= '</table></div>';

    if ($targets) {
        $h .= '<div style="margin-top:1rem;display:flex;justify-content:flex-end;">'
            . '<button type="button" class="rp-btn rp-btn-primary" onclick="rcpOpenReview(\'' . $type . '\')"><i class="las la-paper-plane" aria-hidden="true"></i> ' . $send_lbl . '</button></div>';
    }
    return $h . '</section>';
}

function rp_rcp_emp_table(array $accounts, array $f) {
    $max   = 1000;
    $total = count($accounts);

    $h  = '<section class="rp-panel rp-card" style="margin-top:1.5rem;">';
    $h .= '<h3>Totals by Employee</h3>';
    $h .= '<div class="rp-scroll" style="max-height:540px;overflow:auto;"><table class="rp-tbl"><thead><tr>';
    $h .= '<th style="width:2.5rem;"><input type="checkbox" aria-label="Select all" onclick="rcpToggle(this, \'rcp-chk-emp\')"></th>';
    $h .= '<th>Account Number</th><th>Employee ID</th><th>Employee Name</th><th>Company</th><th>Group</th><th>Department</th><th>Mobile Number</th><th>Send to</th>';
    $h .= '<th class="r">Approved Plan</th><th class="r">Current Charges</th><th class="r">Excess charges</th><th>Actions</th>';
    $h .= '</tr></thead><tbody>';

    // totals per group (from ALL accounts, not only the displayed ones) + grand total
    $grp_tot = array(); $grand = array('n' => 0, 'plan' => 0.0, 'cur' => 0.0, 'excess' => 0.0);
    foreach ($accounts as $a) {
        $gl = trim((string)(isset($a['company_name']) ? $a['company_name'] : '')) . ' / ' . trim((string)$a['group_name']); $gk = strtolower($gl);
        if (!isset($grp_tot[$gk])) $grp_tot[$gk] = array('label' => $gl, 'n' => 0, 'left' => 0, 'plan' => 0.0, 'cur' => 0.0, 'excess' => 0.0);
        $grp_tot[$gk]['n']++; $grp_tot[$gk]['left']++;
        $grp_tot[$gk]['plan'] += (float)$a['plan']; $grp_tot[$gk]['cur'] += (float)$a['cur']; $grp_tot[$gk]['excess'] += (float)$a['excess'];
        $grand['n']++; $grand['plan'] += (float)$a['plan']; $grand['cur'] += (float)$a['cur']; $grand['excess'] += (float)$a['excess'];
    }

    $n = 0;
    foreach ($accounts as $a) {
        if ($n++ >= $max) break;
        $gk = strtolower(trim((string)(isset($a['company_name']) ? $a['company_name'] : '')) . ' / ' . trim((string)$a['group_name']));
        $rcp  = rp_rcp_emp_recipients($a);
        $key  = (string)$a['dm_id'];
        $jkey = rp_e(json_encode($key, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
        $to   = implode(', ', $rcp['to']);

        $h .= '<tr>';
        $h .= '<td>' . (empty($rcp['to']) ? '' : '<input type="checkbox" class="rcp-chk-emp" value="' . rp_e($key) . '">') . '</td>';
        $h .= '<td class="strong">' . rp_e($a['account_number']) . '</td>';
        $h .= '<td>' . rp_e($a['employee_id']) . '</td>';
        $h .= '<td>' . rp_e($a['full_name']) . '</td>';
        $h .= '<td>' . rp_e(isset($a['company_name']) ? $a['company_name'] : '') . '</td>';
        $h .= '<td>' . rp_e($a['group_name']) . '</td>';
        $h .= '<td>' . rp_e($a['department']) . '</td>';
        $h .= '<td>' . rp_e($a['mobile_number']) . '</td>';
        $h .= '<td class="clip" title="' . rp_e($to) . '">' . (empty($rcp['to']) ? '<span class="rp-chip rp-chip-bad">No email</span>' : rp_e($to)) . '</td>';
        $h .= '<td class="r">₱ ' . number_format((float)$a['plan'], 2) . '</td>';
        $h .= '<td class="r">₱ ' . number_format((float)$a['cur'], 2) . '</td>';
        $h .= '<td class="r strong">₱ ' . number_format((float)$a['excess'], 2) . '</td>';
        $h .= '<td>' . (empty($rcp['to']) ? '' : '<button type="button" class="rp-btn" style="height:2rem;padding:0 .8rem;" onclick="rcpPreviewRow(\'emp\', ' . $jkey . ')">Preview &amp; Send</button>') . '</td>';
        $h .= '</tr>';

        // SUBTOTAL row after the last account of each group
        $grp_tot[$gk]['left']--;
        if ($grp_tot[$gk]['left'] === 0) {
            $h .= '<tr style="background:#f8fafc;font-weight:700;"><td></td><td colspan="8" class="strong">SUBTOTAL GROUP - ' . rp_e($grp_tot[$gk]['label']) . ' (' . number_format($grp_tot[$gk]['n']) . ' accounts)</td>'
                . '<td class="r strong">₱ ' . number_format($grp_tot[$gk]['plan'], 2) . '</td>'
                . '<td class="r strong">₱ ' . number_format($grp_tot[$gk]['cur'], 2) . '</td>'
                . '<td class="r strong">₱ ' . number_format($grp_tot[$gk]['excess'], 2) . '</td><td></td></tr>';
        }
    }
    if (!$accounts) { $h .= '<tr><td colspan="13">No employee accounts found.</td></tr>'; }
    $h .= '</tbody>';
    if ($accounts) {
        $h .= '<tfoot><tr style="background:#f1f5f9;font-weight:700;"><td></td><td colspan="8" class="strong">GRAND TOTAL - ALL COMPANIES (' . number_format($grand['n']) . ' accounts)</td>'
            . '<td class="r strong">₱ ' . number_format($grand['plan'], 2) . '</td>'
            . '<td class="r strong">₱ ' . number_format($grand['cur'], 2) . '</td>'
            . '<td class="r strong">₱ ' . number_format($grand['excess'], 2) . '</td><td></td></tr></tfoot>';
    }
    $h .= '</table></div>';

    if ($total > $max) {
        $h .= '<p class="rp-muted" style="margin-top:.75rem;">Showing the first ' . number_format($max) . ' of ' . number_format($total) . ' accounts. Use the Group, Department or Search filter to narrow the list.</p>';
    }
    if ($accounts) {
        $h .= '<div style="margin-top:1rem;display:flex;justify-content:flex-end;">'
            . '<button type="button" class="rp-btn rp-btn-primary" onclick="rcpOpenReview(\'emp\')"><i class="las la-paper-plane" aria-hidden="true"></i> Email Employees (selected)</button></div>';
    }
    return $h . '</section>';
}

function rp_rcp_hub_html(array $f) {
    $cfg = array(
        'csrf'    => rp_rcp_csrf(),
        'filters' => array(
            'start_date' => isset($f['start_date']) ? $f['start_date'] : '',
            'end_date'   => isset($f['end_date']) ? $f['end_date'] : '',
            'grp'        => isset($f['grp']) ? $f['grp'] : '',
            'department' => isset($f['department']) ? $f['department'] : '',
            'q'          => isset($f['q']) ? $f['q'] : '',
            'search_by'  => isset($f['search_by']) ? $f['search_by'] : 'all',
            'excess_only' => !empty($f['excess_only']) ? '1' : '',
            'companies'  => rp_rcp_arr(isset($f['companies']) ? $f['companies'] : array()),
            'carriers'   => rp_rcp_arr(isset($f['carriers']) ? $f['carriers'] : array()),
        ),
    );
    $json = json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    $html = <<<'RCPHUB'
<!-- ========================================================================= -->
<!-- BU ADMIN & PRESIDENT EMAIL MODALS (review, preview, live log) - like list_dm -->
<!-- ========================================================================= -->

<!-- 1. REVIEW -->
<div id="rcpReviewModal" style="display:none;" class="fixed inset-0 z-[99999] flex items-center justify-center bg-black/60 backdrop-blur-md">
    <div class="bg-white rounded-3xl shadow-2xl border border-gray-100 w-full max-w-6xl p-6 mx-4 flex flex-col max-h-[90vh]">
        <div class="flex justify-between items-start pb-4 border-b border-gray-100">
            <div>
                <h3 class="text-lg font-extrabold text-gray-900 tracking-tight flex items-center gap-2">
                    <i class="las la-envelope-open-text text-amber-600 text-xl"></i> Bulk Email Review &amp; Validation
                </h3>
                <p id="rcpReviewCount" class="text-xs text-gray-500 font-medium mt-0.5">0 emails loaded for review</p>
            </div>
            <button type="button" onclick="rcpCloseReview()" class="w-8 h-8 flex items-center justify-center rounded-full bg-gray-100 text-gray-400 hover:text-gray-700 hover:bg-gray-200 transition-all font-bold">✕</button>
        </div>

        <div class="py-3 px-4 my-3 bg-slate-50 border border-slate-200/80 rounded-2xl flex items-center gap-2 flex-wrap">
            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-emerald-50 text-emerald-700 border border-emerald-200 rounded-lg text-xs font-bold"><span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span> Ready: <span id="rcpCountReady">0</span></span>
            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-rose-50 text-rose-700 border border-rose-200 rounded-lg text-xs font-bold"><span class="w-2 h-2 rounded-full bg-rose-500"></span> Missing Email: <span id="rcpCountMissing">0</span></span>
            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-gray-100 text-gray-600 border border-gray-200 rounded-lg text-xs font-bold"><span class="w-2 h-2 rounded-full bg-gray-400"></span> No Data: <span id="rcpCountNoData">0</span></span>
            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-amber-50 text-amber-700 border border-amber-200 rounded-lg text-xs font-bold"><span class="w-2 h-2 rounded-full bg-amber-500"></span> Below ₱1: <span id="rcpCountZero">0</span></span>
        </div>
        <div id="rcpPdfWarn" style="display:none;" class="mb-3 px-4 py-2.5 bg-amber-50 border border-amber-200 text-amber-800 rounded-2xl text-xs font-semibold">
            The Summary PDF cannot be created because the FPDF library was not found on the server. Emails will be sent without the summary PDF (choose Excel format to still attach the summary).
        </div>

        <div class="mb-3 px-4 py-3 bg-white border border-slate-200 rounded-2xl flex items-center gap-x-6 gap-y-2 flex-wrap">
            <span class="text-[10px] font-extrabold text-slate-500 uppercase tracking-wider">Send options</span>
            <label class="inline-flex items-center gap-2 text-xs font-semibold text-gray-700 cursor-pointer">
                <input type="checkbox" id="rcpOptExcess" onchange="rcpOptChanged()" class="rounded border-gray-300 text-emerald-600">
                Only with excess charges (skip below &#8369;1.00)
            </label>
            <label class="inline-flex items-center gap-2 text-xs font-semibold text-gray-700">
                Attachment format
                <select id="rcpOptFmt" class="p-1 border rounded-lg text-[11px] bg-white">
                    <option value="pdf">PDF</option>
                    <option value="excel">Excel (.xls)</option>
                </select>
            </label>
            <span class="ml-auto inline-flex items-center gap-1.5 px-2.5 py-1 bg-slate-900 text-white rounded-lg text-xs font-bold">Will send: <span id="rcpCountSend">0</span></span>
        </div>

        <div class="border border-gray-200 rounded-2xl overflow-y-auto flex-grow max-h-[48vh] shadow-inner bg-white">
            <table class="w-full text-left border-collapse text-xs">
                <thead class="bg-slate-100/80 sticky top-0 z-10 text-slate-700 font-bold uppercase text-[10px] tracking-wider">
                    <tr>
                        <th class="p-3 text-center w-28">Status</th>
                        <th class="p-3" id="rcpThLabel">Group / Department</th>
                        <th class="p-3">Coverage Dates</th>
                        <th class="p-3">Recipient Email</th>
                        <th class="p-3">CC Emails</th>
                        <th class="p-3 text-center w-20" id="rcpThDm" style="display:none;">Attach DM</th>
                        <th class="p-3 text-center w-24" id="rcpThSoa" style="display:none;">Attach SOA</th>
                        <th class="p-3 text-center w-24">Preview</th>
                    </tr>
                </thead>
                <tbody id="rcpReviewBody" class="divide-y divide-gray-100"></tbody>
            </table>
        </div>

        <div class="flex justify-end gap-3 mt-4 pt-3 border-t border-gray-100">
            <button type="button" onclick="rcpCloseReview()" class="px-5 py-2.5 bg-gray-100 text-gray-700 rounded-xl text-xs font-bold hover:bg-gray-200 transition-all">Cancel</button>
            <button type="button" onclick="rcpProceed()" class="px-6 py-2.5 bg-emerald-600 text-white rounded-xl text-xs font-bold hover:bg-emerald-700 shadow-lg shadow-emerald-600/20 transition-all flex items-center gap-2">
                <i class="las la-paper-plane text-sm"></i> Confirm &amp; Send Emails
            </button>
        </div>
    </div>
</div>

<!-- 2. PREVIEW -->
<div id="rcpPreviewModal" style="display:none;" class="fixed inset-0 z-[99999] flex items-center justify-center bg-black/60 backdrop-blur-sm">
    <div class="bg-white rounded-3xl shadow-2xl border border-gray-100 w-full max-w-3xl p-6 mx-4 max-h-[90vh] flex flex-col">
        <div class="flex justify-between items-center mb-4 pb-2 border-b">
            <h3 id="rcpPreviewTitle" class="text-base font-bold text-gray-800">Email Preview &amp; Customization</h3>
            <button type="button" onclick="rcpClosePreview()" class="text-gray-400 hover:text-gray-600 font-bold">✕</button>
        </div>

        <div class="flex flex-col flex-grow overflow-y-auto space-y-3">
            <div>
                <label class="block text-[10px] font-bold text-gray-500 uppercase">To Email (comma-separated)</label>
                <input type="text" id="rcpPvTo" class="w-full p-2 border rounded-xl text-xs bg-gray-50">
            </div>
            <div>
                <label class="block text-[10px] font-bold text-gray-500 uppercase">CC Emails (Comma-separated)</label>
                <input type="text" id="rcpPvCc" class="w-full p-2 border rounded-xl text-xs bg-gray-50" placeholder="e.g. accounting@company.com">
            </div>
            <div>
                <label class="block text-[10px] font-bold text-gray-500 uppercase">Subject</label>
                <input type="text" id="rcpPvSubject" class="w-full p-2 border rounded-xl text-xs bg-gray-50">
            </div>

            <div class="flex flex-col flex-grow">
                <div class="flex justify-between items-center mb-1">
                    <label class="block text-[10px] font-bold text-gray-500 uppercase">Message Body</label>
                    <div class="flex gap-1 bg-gray-100 p-1 rounded-lg">
                        <button type="button" onclick="rcpSwitchMode('visual')" id="rcpBtnVisual" class="px-3 py-1 bg-white shadow-xs text-xs font-bold text-blue-600 rounded-md transition-all">Visual Preview</button>
                        <button type="button" onclick="rcpSwitchMode('code')" id="rcpBtnCode" class="px-3 py-1 text-xs font-bold text-gray-600 rounded-md transition-all">HTML Code</button>
                    </div>
                </div>
                <div id="rcpVisual" class="w-full p-4 border rounded-xl bg-white shadow-inner overflow-y-auto max-h-72"></div>
                <textarea id="rcpPvBody" rows="8" oninput="rcpSyncVisual()" class="w-full p-3 border rounded-xl text-xs bg-gray-50 font-mono hidden"></textarea>
            </div>

            <div>
                <div class="flex justify-between items-center mb-1">
                    <label class="block text-[10px] font-bold text-gray-500 uppercase">Attachments to Include</label>
                    <label class="flex items-center gap-1 text-[10px] font-bold text-gray-500 uppercase">Format
                        <select id="rcpPvFmt" onchange="rcpFmtChanged()" class="p-1 border rounded-lg text-[11px] bg-white normal-case">
                            <option value="pdf">PDF</option>
                            <option value="excel">Excel (.xls)</option>
                        </select>
                    </label>
                    <button type="button" onclick="rcpToggleDm()" class="text-[10px] font-bold text-blue-600 hover:underline">Select / clear all optional files</button>
                </div>
                <div id="rcpPvAtt" class="p-2 border rounded-xl bg-gray-50 text-xs space-y-1 max-h-28 overflow-y-auto"></div>
                <div class="mt-2 pt-2 border-t border-gray-200">
                    <label class="block text-[9px] font-bold text-emerald-600 uppercase mb-1">+ Upload New File (Optional)</label>
                    <input type="file" id="rcpPvFiles" multiple class="w-full p-1 border rounded-lg text-xs bg-white text-gray-600">
                </div>
            </div>

            <div class="flex justify-end gap-2 pt-3 border-t">
                <button type="button" onclick="rcpClosePreview()" class="px-4 py-2 bg-gray-200 text-gray-700 rounded-xl text-xs font-bold hover:bg-gray-300">Cancel</button>
                <button type="button" id="rcpBtnSave" onclick="rcpSaveAndClose()" class="px-4 py-2 bg-blue-600 text-white rounded-xl text-xs font-bold hover:bg-blue-700">Save Changes</button>
                <button type="button" onclick="rcpSendNow()" class="px-5 py-2 bg-emerald-600 text-white rounded-xl text-xs font-bold hover:bg-emerald-700 shadow-md">Send Email Now</button>
            </div>
        </div>
    </div>
</div>

<!-- 3. LIVE LOG -->
<div id="rcpProgressModal" style="display:none;" class="fixed inset-0 z-[99999] flex items-center justify-center bg-black/60 backdrop-blur-md p-4">
    <div class="bg-white rounded-3xl shadow-2xl border border-gray-100 w-full max-w-4xl p-6 md:p-8 mx-4 flex flex-col max-h-[85vh] overflow-hidden">
        <div class="flex items-center justify-between pb-4 border-b border-gray-100 mb-4 shrink-0">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-2xl bg-amber-50 border border-amber-100 flex items-center justify-center shadow-sm">
                    <i class="las la-paper-plane text-amber-600 text-xl animate-pulse"></i>
                </div>
                <div>
                    <h3 class="text-base font-extrabold text-gray-900 tracking-tight">Dispatching Emails</h3>
                    <p class="text-[11px] text-gray-500 font-medium">Sending one email at a time...</p>
                </div>
            </div>
            <span id="rcpProgCounter" class="text-xs font-bold text-amber-700 bg-amber-50 border border-amber-200 px-3 py-1.5 rounded-xl">Email 0/0</span>
        </div>

        <div class="overflow-y-auto flex-grow space-y-4 pr-1">
            <div class="bg-slate-50/80 border border-slate-200/80 p-4 rounded-2xl">
                <div class="flex justify-between items-center mb-2">
                    <span id="rcpProgText" class="text-sm md:text-base font-extrabold text-slate-900">Initializing dispatch process...</span>
                    <span id="rcpProgPct" class="text-xs font-extrabold text-emerald-600 bg-emerald-50 px-2 py-0.5 rounded-md border border-emerald-200">0%</span>
                </div>
                <div class="w-full bg-slate-200 rounded-full h-3.5 overflow-hidden p-0.5 border border-slate-300 shadow-inner">
                    <div id="rcpProgBar" class="bg-gradient-to-r from-emerald-500 to-teal-500 h-2.5 rounded-full transition-all duration-400 shadow-sm" style="width:0%"></div>
                </div>
            </div>
            <div class="flex flex-col min-h-[260px] max-h-[320px] bg-slate-950 text-slate-200 text-xs font-mono p-4 rounded-2xl shadow-inner border border-slate-800 overflow-hidden">
                <div class="flex items-center justify-between pb-2 mb-2 border-b border-slate-800/80 text-[11px] text-slate-400 uppercase tracking-wider font-bold shrink-0">
                    <span>Live Terminal Activity Log</span>
                    <span class="flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-emerald-500 animate-ping"></span> Live</span>
                </div>
                <div id="rcpProgLog" class="flex-grow overflow-y-auto space-y-1.5 pr-2">
                    <div class="text-slate-500 italic">Waiting for dispatch to start...</div>
                </div>
            </div>
        </div>

        <div class="flex justify-end pt-4 mt-4 border-t border-gray-100 shrink-0">
            <button type="button" id="rcpCloseBtn" onclick="rcpCloseProgress()" style="display:none;" class="px-6 py-2.5 bg-slate-900 text-white rounded-xl text-xs font-bold hover:bg-slate-800 shadow-lg transition-all flex items-center gap-2">
                <i class="las la-check-circle text-base"></i> Close &amp; Reload Page
            </button>
        </div>
    </div>
</div>

<!-- 4. LOADER -->
<div id="rcpLoader" style="display:none;" class="fixed inset-0 z-[999999] flex flex-col items-center justify-center bg-slate-900/60 backdrop-blur-sm">
    <div class="bg-white p-6 rounded-2xl shadow-2xl flex flex-col items-center space-y-3 border border-slate-100">
        <i class="las la-spinner animate-spin text-4xl text-amber-600"></i>
        <p class="text-xs font-bold text-slate-700 tracking-wide uppercase">Preparing emails, please wait...</p>
    </div>
</div>

<script>
const RCP_CFG = __RCP_CONFIG__;
let rcpItems = [];
let rcpCur = -1;
let rcpType = 'group';
let rcpDirect = false;   // preview opened straight from a table row (no review window behind it)

function rcpEsc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
        return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
    });
}
function rcpToggle(src, cls) { document.querySelectorAll('.' + cls).forEach(function (cb) { cb.checked = src.checked; }); }
function rcpIsEmail(e) { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(e); }
function rcpEmailsValid(str) {
    const p = String(str || '').split(/[;,\s]+/).filter(Boolean);
    return p.length > 0 && p.every(rcpIsEmail);
}
function rcpStatus(it) {
    if (!it.has_data) return 'nodata';
    if (!rcpEmailsValid(it.recipient_email)) return 'missing';
    return 'ready';
}
function rcpBadge(st) {
    if (st === 'ready') return '<span class="px-2.5 py-1 bg-emerald-50 text-emerald-700 rounded-lg text-[10px] font-bold block text-center border border-emerald-200">Ready</span>';
    if (st === 'missing') return '<span class="px-2.5 py-1 bg-rose-50 text-rose-700 rounded-lg text-[10px] font-bold block text-center border border-rose-200">Missing Email</span>';
    return '<span class="px-2.5 py-1 bg-gray-100 text-gray-600 rounded-lg text-[10px] font-bold block text-center border border-gray-200">No Data</span>';
}
function rcpLoader(on) { document.getElementById('rcpLoader').style.display = on ? 'flex' : 'none'; }

async function rcpFetchJson(url, options) {
    const res = await fetch(url, options);
    const text = await res.text();
    try { return JSON.parse(text); }
    catch (e) {
        console.error('Non-JSON response from ' + url + ' (HTTP ' + res.status + '):', text);
        const snippet = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().substring(0, 300);
        throw new Error('Server returned a non-JSON response (HTTP ' + res.status + ')' + (snippet ? ': ' + snippet : ''));
    }
}

async function rcpLoad(type, keys) {
    rcpType = type;
    rcpLoader(true);
    try {
        const data = await rcpFetchJson('reports.php?rcp_ajax=review', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({csrf: RCP_CFG.csrf, type: type, keys: keys, filters: RCP_CFG.filters})
        });
        rcpLoader(false);
        if (data.status !== 'success') throw new Error(data.message || 'Server error');
        rcpItems = data.items || [];
        document.getElementById('rcpPdfWarn').style.display = (type !== 'emp' && !data.summary_pdf_available) ? 'block' : 'none';
        return rcpItems.length > 0;
    } catch (err) {
        rcpLoader(false);
        alert('Error: ' + err.message);
        return false;
    }
}

async function rcpOpenReview(type) {
    const cls = type === 'group' ? '.rcp-chk-group' : (type === 'dept' ? '.rcp-chk-dept' : '.rcp-chk-emp');
    const keys = Array.from(document.querySelectorAll(cls + ':checked')).map(function (c) { return c.value; });
    if (!keys.length) { alert('Please select at least one ' + (type === 'group' ? 'group' : (type === 'dept' ? 'department' : 'employee')) + '.'); return; }
    rcpDirect = false;
    if (await rcpLoad(type, keys)) { rcpSyncOpts(); rcpRenderReview(); document.getElementById('rcpReviewModal').style.display = 'flex'; }
}

// Open the review window for a ready-made list of keys (used by the Debit Masterfile report: key = debit memo id)
async function rcpOpenReviewKeys(type, keys) {
    if (!keys || !keys.length) { alert('Please select at least one row.'); return; }
    rcpDirect = false;
    if (await rcpLoad(type, keys)) { rcpSyncOpts(); rcpRenderReview(); document.getElementById('rcpReviewModal').style.display = 'flex'; }
}

async function rcpPreviewRow(type, key) {
    rcpDirect = true;
    if (await rcpLoad(type, [key])) { rcpPreview(0); }
}

function rcpCloseReview() { document.getElementById('rcpReviewModal').style.display = 'none'; }

function rcpHasExcess(it) { return Number(it.excess || 0) >= 1; }
function rcpExcessOnly() { const c = document.getElementById('rcpOptExcess'); return !!(c && c.checked); }
// an email is sent only when it is Ready (data + valid email) and, with "only with excess charges" on, its excess is above zero
function rcpEligible(it) {
    if (rcpStatus(it) !== 'ready') return false;
    if (rcpExcessOnly() && !rcpHasExcess(it)) return false;
    return true;
}
function rcpOptChanged() { rcpRenderReview(); }
// the "Only with excess charges" send option starts the same as the search filter (checked in the filter = checked here)
function rcpSyncOpts() {
    const c = document.getElementById('rcpOptExcess');
    if (c) c.checked = !!(RCP_CFG.filters && RCP_CFG.filters.excess_only && RCP_CFG.filters.excess_only !== '0');
}

function rcpCounters() {
    let r = 0, m = 0, n = 0, z = 0, send = 0;
    rcpItems.forEach(function (it) {
        const s = rcpStatus(it);
        if (s === 'ready') { r++; if (!rcpHasExcess(it)) z++; } else if (s === 'missing') m++; else n++;
        if (rcpEligible(it)) send++;
    });
    document.getElementById('rcpCountReady').innerText = r;
    document.getElementById('rcpCountMissing').innerText = m;
    document.getElementById('rcpCountNoData').innerText = n;
    document.getElementById('rcpCountZero').innerText = z;
    document.getElementById('rcpCountSend').innerText = send;
}

function rcpRenderReview() {
    const tb = document.getElementById('rcpReviewBody');
    tb.innerHTML = '';
    const anyEmp = rcpItems.some(function (x) { return x.type === 'emp'; });
    document.getElementById('rcpThLabel').innerText = (rcpType === 'emp') ? 'Employee / Account' : (rcpType === 'all' ? 'Group / Department / Employee' : 'Group / Department');
    document.getElementById('rcpThDm').style.display = anyEmp ? '' : 'none';
    document.getElementById('rcpThSoa').style.display = anyEmp ? '' : 'none';
    rcpItems.forEach(function (it, idx) {
        const tr = document.createElement('tr');
        tr.className = 'hover:bg-slate-50/80 transition-colors' + (rcpEligible(it) ? '' : ' opacity-50');
        tr.innerHTML =
            '<td class="p-3 align-middle" id="rcpBadge_' + idx + '">' + rcpBadge(rcpStatus(it)) + '</td>' +
            '<td class="p-3 align-middle"><div class="font-bold text-gray-900">' + rcpEsc(it.label) + ' ' + rcpTypeBadge(it) + '</div>' +
                '<div class="text-[10px] text-gray-500">' + Number(it.account_count || 0).toLocaleString() + ' accounts' +
                (it.names ? ' &bull; ' + rcpEsc(it.names) : '') + ' &bull; Excess ₱ ' + Number(it.excess || 0).toLocaleString('en-US', {minimumFractionDigits: 2}) + '</div></td>' +
            '<td class="p-3 align-middle text-gray-700">' + rcpEsc(it.coverage) + '</td>' +
            '<td class="p-3 align-middle"><input type="text" value="' + rcpEsc(it.recipient_email) + '" oninput="rcpSetField(' + idx + ', \'recipient_email\', this.value)" class="w-full p-1.5 border rounded-lg text-xs bg-white"></td>' +
            '<td class="p-3 align-middle"><input type="text" value="' + rcpEsc(it.cc_emails) + '" oninput="rcpSetField(' + idx + ', \'cc_emails\', this.value)" class="w-full p-1.5 border rounded-lg text-xs bg-white" placeholder="cc@company.com"></td>' +
            rcpEmpCells(it, idx) +
            '<td class="p-3 align-middle text-center"><button type="button" onclick="rcpPreview(' + idx + ')" class="px-3 py-1.5 bg-blue-50 text-blue-700 border border-blue-200 rounded-lg text-[11px] font-bold hover:bg-blue-100">Preview</button></td>';
        tb.appendChild(tr);
    });
    document.getElementById('rcpReviewCount').innerText = rcpItems.length + ' emails loaded for review';
    rcpCounters();
}

/* employee rows: choose to attach the Debit Memo and / or the SOA */
function rcpTypeBadge(it) {
    const m = {group: ['President', 'bg-amber-50 text-amber-700 border-amber-200'], dept: ['BU Admin', 'bg-sky-50 text-sky-700 border-sky-200'], emp: ['Employee', 'bg-violet-50 text-violet-700 border-violet-200']};
    const t = m[it.type] || ['', ''];
    return t[0] ? '<span class="ml-1 px-1.5 py-0.5 border rounded text-[9px] font-bold align-middle ' + t[1] + '">' + t[0] + '</span>' : '';
}
function rcpEmpCells(it, idx) {
    if (!rcpItems.some(function (x) { return x.type === 'emp'; })) return '';
    if (it.type !== 'emp') return '<td class="p-3 align-middle text-center text-gray-300">-</td><td class="p-3 align-middle text-center text-gray-300">-</td>';
    const dm = (it.attachments || []).filter(function (a) { return a.kind === 'dm'; });
    const soa = (it.attachments || []).filter(function (a) { return a.kind === 'soa'; });
    let h = '<td class="p-3 align-middle text-center">' +
        (dm.length ? '<input type="checkbox" class="rounded border-gray-300 text-blue-600" ' + (dm.every(function (a) { return a.checked; }) ? 'checked' : '') + ' onchange="rcpSetAtt(' + idx + ', \'dm\', this.checked)">' : '<span class="text-[10px] text-gray-400">-</span>') +
        '</td>';
    h += '<td class="p-3 align-middle text-center">' +
        (soa.length ? '<input type="checkbox" class="rounded border-gray-300 text-blue-600" ' + (soa.every(function (a) { return a.checked; }) ? 'checked' : '') + ' onchange="rcpSetAtt(' + idx + ', \'soa\', this.checked)">' +
            '<div class="text-[9px] text-gray-400">' + soa.length + ' file(s)</div>' : '<span class="text-[10px] text-gray-400">No SOA</span>') +
        '</td>';
    return h;
}
function rcpSetAtt(idx, kind, val) {
    (rcpItems[idx].attachments || []).forEach(function (a) { if (a.kind === kind) a.checked = val; });
}

function rcpSetField(idx, field, value) {
    rcpItems[idx][field] = value;
    const b = document.getElementById('rcpBadge_' + idx);
    if (b) b.innerHTML = rcpBadge(rcpStatus(rcpItems[idx]));
    const row = b ? b.parentNode : null;
    if (row) row.classList.toggle('opacity-50', !rcpEligible(rcpItems[idx]));
    rcpCounters();
}

/* ---------- preview ---------- */
function rcpSwitchMode(mode) {
    const vis = document.getElementById('rcpVisual'), code = document.getElementById('rcpPvBody');
    const bv = document.getElementById('rcpBtnVisual'), bc = document.getElementById('rcpBtnCode');
    if (mode === 'visual') {
        vis.style.display = 'block'; code.classList.add('hidden');
        bv.className = 'px-3 py-1 bg-white shadow-xs text-xs font-bold text-blue-600 rounded-md transition-all';
        bc.className = 'px-3 py-1 text-xs font-bold text-gray-600 rounded-md transition-all';
        vis.innerHTML = code.value;
    } else {
        vis.style.display = 'none'; code.classList.remove('hidden');
        bc.className = 'px-3 py-1 bg-white shadow-xs text-xs font-bold text-blue-600 rounded-md transition-all';
        bv.className = 'px-3 py-1 text-xs font-bold text-gray-600 rounded-md transition-all';
    }
}
function rcpSyncVisual() { document.getElementById('rcpVisual').innerHTML = document.getElementById('rcpPvBody').value; }

async function rcpPreview(idx) {
    const li = rcpItems[idx];
    if (li.light) {
        rcpLoader(true);
        try {
            const data = await rcpFetchJson('reports.php?rcp_ajax=review', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({csrf: RCP_CFG.csrf, type: li.type, keys: [li.key], filters: RCP_CFG.filters})
            });
            rcpLoader(false);
            if (data.status !== 'success' || !data.items || !data.items[0] || !data.items[0].has_data) throw new Error(data.message || 'Could not load the email');
            li.subject = data.items[0].subject;
            li.html_content = data.items[0].html_content;
            li.light = false;
        } catch (err) {
            rcpLoader(false);
            alert('Error: ' + err.message);
            return;
        }
    }
    rcpShowPreview(idx);
}

function rcpShowPreview(idx) {
    rcpCur = idx;
    const it = rcpItems[idx];
    document.getElementById('rcpPreviewTitle').innerText = 'Email Preview & Customization - ' + it.label;
    document.getElementById('rcpPvTo').value = it.recipient_email || '';
    document.getElementById('rcpPvCc').value = it.cc_emails || '';
    document.getElementById('rcpPvSubject').value = it.subject || '';
    document.getElementById('rcpPvBody').value = it.html_content || '';
    document.getElementById('rcpPvFiles').value = '';
    document.getElementById('rcpBtnSave').style.display = rcpDirect ? 'none' : '';

    const fm = document.getElementById('rcpPvFmt');
    if (fm) fm.value = it.fmt || (document.getElementById('rcpOptFmt') ? document.getElementById('rcpOptFmt').value : 'pdf') || 'pdf';
    rcpRenderAtt(it);

    rcpSwitchMode('visual');
    document.getElementById('rcpPreviewModal').style.display = 'flex';
}

// attachment list; the Summary and Debit Memo files follow the chosen format (PDF / Excel). SOA files always stay PDF.
function rcpAttName(a, fmt) {
    if (a.kind === 'summary' || a.kind === 'dm') return String(a.name).replace(/\.(pdf|xls)$/i, fmt === 'excel' ? '.xls' : '.pdf');
    return a.name;
}
function rcpRenderAtt(it) {
    const fmt = document.getElementById('rcpPvFmt').value;
    let h = '';
    (it.attachments || []).forEach(function (a, i) {
        h += '<label class="flex items-center gap-2 py-0.5 px-1 hover:bg-gray-100 rounded cursor-pointer">' +
             '<input type="checkbox" class="rcp-att rounded border-gray-300 text-blue-600" data-i="' + i + '"' + (a.checked ? ' checked' : '') + '>' +
             '<span class="font-medium text-gray-700">' + rcpEsc(rcpAttName(a, fmt)) + '</span>' +
             (a.kind === 'summary' ? '<span class="text-[9px] font-bold text-emerald-600 bg-emerald-50 border border-emerald-200 rounded px-1.5">SUMMARY REPORT</span>' : '') +
             (a.kind === 'soa' ? '<span class="text-[9px] font-bold text-blue-600 bg-blue-50 border border-blue-200 rounded px-1.5">SOA</span>' : '') +
             (a.kind === 'dm' && it.type === 'emp' ? '<span class="text-[9px] font-bold text-purple-600 bg-purple-50 border border-purple-200 rounded px-1.5">DEBIT MEMO</span>' : '') +
             '</label>';
    });
    document.getElementById('rcpPvAtt').innerHTML = h || '<span class="text-gray-400 italic">No attachments.</span>';
}
function rcpFmtChanged() {
    const it = rcpItems[rcpCur];
    document.querySelectorAll('#rcpPvAtt .rcp-att').forEach(function (b) { it.attachments[b.getAttribute('data-i')].checked = b.checked; });
    rcpRenderAtt(it);
}

function rcpToggleDm() {
    const boxes = Array.from(document.querySelectorAll('#rcpPvAtt .rcp-att')).filter(function (b) {
        return rcpItems[rcpCur].attachments[b.getAttribute('data-i')].kind !== 'summary';
    });
    const anyOff = boxes.some(function (b) { return !b.checked; });
    boxes.forEach(function (b) { b.checked = anyOff; });
}

function rcpReadPreview() {
    const it = rcpItems[rcpCur];
    it.recipient_email = document.getElementById('rcpPvTo').value.trim();
    it.cc_emails = document.getElementById('rcpPvCc').value.trim();
    it.subject = document.getElementById('rcpPvSubject').value;
    it.html_content = document.getElementById('rcpPvBody').value;
    document.querySelectorAll('#rcpPvAtt .rcp-att').forEach(function (b) {
        it.attachments[b.getAttribute('data-i')].checked = b.checked;
    });
    it.extra_files = Array.from(document.getElementById('rcpPvFiles').files || []);
    it.fmt = document.getElementById('rcpPvFmt').value;
    return it;
}

function rcpClosePreview() { document.getElementById('rcpPreviewModal').style.display = 'none'; }

function rcpSaveAndClose() {
    rcpReadPreview();
    rcpClosePreview();
    if (!rcpDirect) rcpRenderReview();
}

function rcpSendNow() {
    const it = rcpReadPreview();
    if (rcpStatus(it) !== 'ready') { alert('This email cannot be sent: ' + (it.has_data ? 'please enter a valid recipient email.' : 'there is no data for these filters.')); return; }
    if (!it.subject.trim() || !it.html_content.trim()) { alert('Subject and message cannot be empty.'); return; }
    if (!confirm('Send this email to ' + it.recipient_email + '?')) return;
    rcpClosePreview();
    rcpCloseReview();
    rcpDispatch([it]);
}

/* ---------- send ---------- */
async function rcpSendAll() {
    rcpDirect = false;
    rcpType = 'all';
    rcpLoader(true);
    try {
        let all = [];
        let pdfOk = true;
        for (const t of ['group', 'dept', 'emp']) {
            const data = await rcpFetchJson('reports.php?rcp_ajax=review', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({csrf: RCP_CFG.csrf, type: t, all: true, light: true, keys: [], filters: RCP_CFG.filters})
            });
            if (data.status !== 'success') throw new Error(data.message || 'Server error');
            if (t !== 'emp' && !data.summary_pdf_available) pdfOk = false;
            all = all.concat(data.items || []);
        }
        rcpLoader(false);
        if (!all.length) { alert('There are no emails to send for these filters.'); return; }
        rcpItems = all;
        document.getElementById('rcpPdfWarn').style.display = pdfOk ? 'none' : 'block';
        rcpSyncOpts();
        rcpRenderReview();
        document.getElementById('rcpReviewModal').style.display = 'flex';
    } catch (err) {
        rcpLoader(false);
        alert('Error: ' + err.message);
    }
}

function rcpProceed() {
    const ready = rcpItems.filter(rcpEligible);
    if (!ready.length) { alert(rcpExcessOnly() ? 'There is nothing to send: no ready email has excess charges of ₱1.00 or more.' : 'There is nothing ready to send. Check the recipient emails.'); return; }
    const skipped = rcpItems.length - ready.length;
    const nG = ready.filter(function (x) { return x.type === 'group'; }).length;
    const nD = ready.filter(function (x) { return x.type === 'dept'; }).length;
    const nE = ready.filter(function (x) { return x.type === 'emp'; }).length;
    const msg = 'Send ' + ready.length + ' email(s)?\n' + nG + ' President, ' + nD + ' BU Admin / Coordinator, ' + nE + ' Employee' +
        (skipped ? '\n' + skipped + ' will be skipped (missing email / no data' + (rcpExcessOnly() ? ' / below ₱1 excess' : '') + ').' : '') +
        '\nAttachment format: ' + (document.getElementById('rcpOptFmt').value === 'excel' ? 'Excel' : 'PDF');
    if (!confirm(msg)) return;
    rcpCloseReview();
    rcpDispatch(ready);
}

async function rcpDispatch(items) {
    const modal = document.getElementById('rcpProgressModal');
    const log = document.getElementById('rcpProgLog');
    const bar = document.getElementById('rcpProgBar');
    const pct = document.getElementById('rcpProgPct');
    const txt = document.getElementById('rcpProgText');
    const cnt = document.getElementById('rcpProgCounter');
    const closeBtn = document.getElementById('rcpCloseBtn');

    modal.style.display = 'flex';
    closeBtn.style.display = 'none';
    log.innerHTML = '<div class="text-slate-400">Starting: ' + items.length + ' email(s) to send...</div>';
    bar.style.width = '0%'; pct.innerText = '0%';
    txt.innerText = 'Sending emails...';
    cnt.innerText = 'Email 0/' + items.length;

    let ok = 0, fail = 0, done = 0;
    const clientFails = [];
    for (const it of items) {
        const attOn = it.attachments.filter(function (a) { return a.checked; }).length + (it.extra_files ? it.extra_files.length : 0);
        log.innerHTML += '<div class="text-sky-300">&gt; Preparing ' + rcpEsc(it.label) + ' (' + attOn + ' attachment' + (attOn === 1 ? '' : 's') + ')...</div>';
        log.scrollTop = log.scrollHeight;

        const fd = new FormData();
        fd.append('csrf', RCP_CFG.csrf);
        fd.append('first', done === 0 ? '1' : '0');
        fd.append('type', it.type);
        fd.append('key', it.key);
        fd.append('to', it.recipient_email);
        fd.append('cc', it.cc_emails || '');
        fd.append('subject', it.subject);
        fd.append('html_content', it.html_content);
        fd.append('include_summary', it.attachments.some(function (a) { return a.kind === 'summary' && a.checked; }) ? '1' : '0');
        fd.append('dm_ids', it.attachments.filter(function (a) { return a.kind === 'dm' && a.checked; }).map(function (a) { return a.dm_id; }).join(','));
        fd.append('soa_files', JSON.stringify(it.attachments.filter(function (a) { return a.kind === 'soa' && a.checked; }).map(function (a) { return a.name; })));
        fd.append('attach_format', it.fmt || document.getElementById('rcpOptFmt').value || 'pdf');
        Object.keys(RCP_CFG.filters).forEach(function (k) {
            const v = RCP_CFG.filters[k];
            if (Array.isArray(v)) { v.forEach(function (x) { fd.append(k + '[]', x); }); } else { fd.append(k, v); }
        });
        (it.extra_files || []).forEach(function (f) { fd.append('additional_attachments[]', f); });

        try {
            const data = await rcpFetchJson('reports.php?rcp_ajax=send', {method: 'POST', body: fd});
            if (data.status === 'success') {
                ok += data.success_count || 0;
                fail += data.fail_count || 0;
                (data.success_details || []).forEach(function (s) { log.innerHTML += '<div class="text-emerald-400">+ ' + rcpEsc(s) + '</div>'; });
                (data.failed_details || []).forEach(function (s) { log.innerHTML += '<div class="text-rose-400">- ' + rcpEsc(s) + '</div>'; });
            } else {
                fail++;
                clientFails.push({label: it.label, message: data.message || 'Server error'});
                log.innerHTML += '<div class="text-rose-400">- ' + rcpEsc(it.label) + ': ' + rcpEsc(data.message || 'Server error') + '</div>';
            }
        } catch (e) {
            fail++;
            clientFails.push({label: it.label, message: e.message});
            log.innerHTML += '<div class="text-rose-400">- ' + rcpEsc(it.label) + ': ' + rcpEsc(e.message) + '</div>';
        }

        done++;
        const p = Math.round(done / items.length * 100);
        bar.style.width = p + '%'; pct.innerText = p + '%';
        txt.innerText = 'Processed: ' + done + ' / ' + items.length + ' emails (' + p + '%)';
        cnt.innerText = 'Email ' + done + '/' + items.length;
        log.scrollTop = log.scrollHeight;
    }

    // like list_dm: the admins get a report (Total Processed / Successful / Failed + CSV summary)
    log.innerHTML += '<div class="text-sky-300">&gt; Sending the dispatch report to the admins...</div>';
    log.scrollTop = log.scrollHeight;
    try {
        const rep = await rcpFetchJson('reports.php?rcp_ajax=admin_report', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({csrf: RCP_CFG.csrf, client_fails: clientFails})
        });
        if (rep.status === 'success') {
            log.innerHTML += '<div class="text-emerald-400">+ Admin report sent to: ' + rcpEsc((rep.recipients || []).join(', ')) +
                ' (Total processed: ' + rep.total + ', Successful: ' + rep.success + ', Failed: ' + rep.failed + ')</div>';
        } else {
            log.innerHTML += '<div class="text-rose-400">- Admin report: ' + rcpEsc(rep.message || 'could not be sent') + '</div>';
        }
    } catch (e) {
        log.innerHTML += '<div class="text-rose-400">- Admin report: ' + rcpEsc(e.message) + '</div>';
    }
    log.scrollTop = log.scrollHeight;

    txt.innerHTML = 'Completed! <span style="color:#10b981;font-weight:bold;">Success: ' + ok + '</span>, <span style="color:' + (fail > 0 ? '#ef4444' : '#64748b') + ';font-weight:bold;">Failed: ' + fail + '</span>';
    closeBtn.style.display = 'flex';
}

function rcpCloseProgress() {
    document.getElementById('rcpProgressModal').style.display = 'none';
    window.location.reload();
}
</script>
RCPHUB;
    return str_replace('__RCP_CONFIG__', $json, $html);
}

function rp_rcp_breakdown(array $accounts, $f = null) {
    if (!is_array($f)) {
        $f = array('start_date' => '', 'end_date' => '', 'grp' => '', 'department' => '', 'q' => '', 'search_by' => 'all', 'excess_only' => '', 'companies' => array(), 'carriers' => array());
    }

    $group_targets = rp_rcp_targets($accounts, 'group');
    $dept_targets  = rp_rcp_targets($accounts, 'dept');

    // how many emails "Send All" will prepare
    $n_group = 0; $n_dept = 0; $n_emp = 0;
    foreach ($group_targets as $tt) { if (!empty($tt['to'])) $n_group++; }
    foreach ($dept_targets as $tt)  { if (!empty($tt['to'])) $n_dept++; }
    foreach ($accounts as $aa) { $rr = rp_rcp_emp_recipients($aa); if (!empty($rr['to'])) $n_emp++; }

    $h  = '<section class="rp-panel rp-card" style="margin-bottom:1.5rem;display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;">'
        . '<div><h3 style="margin:0;">Send all emails</h3>'
        . '<p class="rp-muted" style="margin:.25rem 0 0;">' . number_format($n_group) . ' Company President email(s) &bull; ' . number_format($n_dept) . ' BU Admin email(s) (department / group / company) &bull; ' . number_format($n_emp) . ' Employee(s), using the filters above.</p></div>'
        . '<button type="button" class="rp-btn rp-btn-primary" onclick="rcpSendAll()"><i class="las la-paper-plane" aria-hidden="true"></i> Send All (President, BU Admin &amp; Employee)</button>'
        . '</section>';
    $panes = array(
        'rcpPaneTree' => array('Report by Company &gt; Group &gt; Department', '',                                   rp_rcp_tree_table($accounts, $f)),
        'rcpPanePres' => array('Presidents (by Company)',                        number_format(count($group_targets)), rp_rcp_table('group', $group_targets, $f)),
        'rcpPaneBu'   => array('BU Admins (by Department / Group / Company)',    number_format(count($dept_targets)),  rp_rcp_table('dept',  $dept_targets,  $f)),
        'rcpPaneEmp'  => array('Totals by Employee',                             number_format(count($accounts)),      rp_rcp_emp_table($accounts, $f)),
    );
    $h .= '<style>
.rcp-tabs{display:flex;flex-wrap:wrap;gap:.35rem;border-bottom:1px solid var(--line);margin:0 0 1rem}
.rcp-tab{border:1px solid transparent;border-bottom:0;background:transparent;padding:.6rem 1rem;border-radius:12px 12px 0 0;font:inherit;font-size:.8125rem;font-weight:700;color:#64748b;cursor:pointer;margin-bottom:-1px}
.rcp-tab:hover{color:var(--ink)}
.rcp-tab.on{background:#fff;color:#0f766e;border-color:var(--line)}
.rcp-tab i{font-style:normal;margin-left:.4rem;background:#e2e8f0;color:#334155;border-radius:999px;font-size:.65rem;padding:.05rem .45rem}
.rcp-tab.on i{background:#ccfbf1;color:#0f766e}
.rcp-pane[hidden]{display:none}
</style>';
    $h .= '<div class="rcp-tabs" role="tablist">';
    $first = true;
    foreach ($panes as $id => $p) {
        $h .= '<button type="button" role="tab" class="rcp-tab' . ($first ? ' on' : '') . '" data-pane="' . $id . '" onclick="rcpTab(\'' . $id . '\')">' . $p[0] . ($p[1] !== '' ? ' <i>' . $p[1] . '</i>' : '') . '</button>';
        $first = false;
    }
    $h .= '</div>';
    $first = true;
    foreach ($panes as $id => $p) {
        $h .= '<div class="rcp-pane" id="' . $id . '"' . ($first ? '' : ' hidden') . '>' . $p[2] . '</div>';
        $first = false;
    }
    $h .= '<script>
function rcpTab(id){
  document.querySelectorAll(".rcp-pane").forEach(function(p){p.hidden=(p.id!==id);});
  document.querySelectorAll(".rcp-tab").forEach(function(b){b.classList.toggle("on",b.getAttribute("data-pane")===id);});
  try{sessionStorage.setItem("rcpTab",id);}catch(e){}
}
(function(){try{var t=sessionStorage.getItem("rcpTab");if(t&&document.getElementById(t))rcpTab(t);}catch(e){}})();
</script>';
    $h .= rp_rcp_hub_html($f);
    return $h;
}

function rp_rcp_list(array $rows, array $f, $role, $total, $preview) {
    return rp_rcp_breakdown($rows, $f);
}
?>