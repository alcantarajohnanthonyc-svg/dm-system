<?php
/**
 * org_mapping.php - shared Company > Group > Department mapping (Presidents per company, BU Admins per group / department).
 * Used by email_mapping.php (setup screens), get_email_recipients() and the reports.
 */

// ===========================================================================
//  ORG MAPPING  (Company > Group > Department)
//    org_company_presidents : many Presidents per Company
//    org_unit_admins        : many BU Admins per Group (department = '' -> whole group) or per Department
//  Lookup rule for an account:  President = its Company's presidents
//                               BU Admin  = its Department's admins, else its Group's admins
// ===========================================================================
if (!function_exists('org_set_pdo')) {
    function org_set_pdo($pdo = null)
    {
        static $p = null;
        if ($pdo instanceof PDO) { $p = $pdo; }
        return $p;
    }
}
if (!function_exists('org_norm')) {
    function org_norm($v)
    {
        return strtolower(trim(preg_replace('/\s+/', ' ', (string)$v)));
    }
}
if (!function_exists('org_h')) {
    function org_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('org_ensure_tables')) {
    function org_ensure_tables(PDO $pdo)
    {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS org_company_presidents (
                id INT AUTO_INCREMENT PRIMARY KEY,
                company VARCHAR(150) NOT NULL,
                president_name VARCHAR(255) NULL,
                president_email VARCHAR(255) NOT NULL,
                created_at DATETIME NULL,
                INDEX idx_org_company (company(60))
            ) DEFAULT CHARSET=utf8mb4");
            $pdo->exec("CREATE TABLE IF NOT EXISTS org_unit_admins (
                id INT AUTO_INCREMENT PRIMARY KEY,
                company VARCHAR(150) NOT NULL,
                group_name VARCHAR(150) NOT NULL DEFAULT '',
                department VARCHAR(150) NOT NULL DEFAULT '',
                admin_name VARCHAR(255) NULL,
                admin_email VARCHAR(255) NOT NULL,
                created_at DATETIME NULL,
                INDEX idx_org_unit (company(50), group_name(50), department(50))
            ) DEFAULT CHARSET=utf8mb4");
            return true;
        } catch (Throwable $e) {
            error_log('org_ensure_tables: ' . $e->getMessage());
            return false;
        }
    }
}
// All mapping rows keyed by normalised names (loaded once per request)
if (!function_exists('org_maps')) {
    function org_maps($reload = false)
    {
        static $maps = null;
        if ($maps !== null && !$reload) return $maps;
        $maps = array('presidents' => array(), 'admins' => array());
        $pdo = org_set_pdo();
        if (!$pdo) return $maps;
        try {
            foreach ($pdo->query("SELECT company, president_name, president_email FROM org_company_presidents ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $maps['presidents'][org_norm($r['company'])][] = array('name' => trim((string)$r['president_name']), 'email' => trim((string)$r['president_email']));
            }
            foreach ($pdo->query("SELECT company, group_name, department, admin_name, admin_email FROM org_unit_admins ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = org_norm($r['company']) . '|' . org_norm($r['group_name']) . '|' . org_norm($r['department']);
                $maps['admins'][$k][] = array('name' => trim((string)$r['admin_name']), 'email' => trim((string)$r['admin_email']));
            }
        } catch (Throwable $e) {
            // tables not created yet: no mapping -> callers fall back to the old per-account columns
        }
        return $maps;
    }
}
// For one account_emails row: ['presidents' => [emails], 'bu_admins' => [emails], 'bu_admin_scope' => 'department'|'group'|'company'|'']
if (!function_exists('org_lookup')) {
    function org_lookup(array $row)
    {
        $m = org_maps();
        $c = org_norm(isset($row['company']) ? $row['company'] : '');
        $g = org_norm(isset($row['group_name']) ? $row['group_name'] : '');
        $d = org_norm(isset($row['department']) ? $row['department'] : '');
        $pres = ($c !== '' && isset($m['presidents'][$c])) ? $m['presidents'][$c] : array();
        $adm = array(); $scope = '';
        if ($c !== '') {
            if ($g !== '' && $d !== '' && isset($m['admins']["$c|$g|$d"])) { $adm = $m['admins']["$c|$g|$d"]; $scope = 'department'; }
            elseif ($g !== '' && isset($m['admins']["$c|$g|"])) { $adm = $m['admins']["$c|$g|"]; $scope = 'group'; }
            elseif (isset($m['admins']["$c||"])) { $adm = $m['admins']["$c||"]; $scope = 'company'; }
        }
        $emails = function ($list) { return array_values(array_filter(array_map(function ($x) { return $x['email']; }, $list))); };
        return array('presidents' => $emails($pres), 'bu_admins' => $emails($adm), 'bu_admin_scope' => $scope);
    }
}

// BU Admin scopes an account falls under, nearest first: its department, its group, its whole company.
// A BU Admin sees everything under the level where he/she is set (inclusive).
if (!function_exists('org_scopes')) {
    function org_scopes($company, $group, $dept)
    {
        $m = org_maps();
        $c = org_norm($company); $g = org_norm($group); $d = org_norm($dept);
        $out = array();
        if ($c === '') return $out;
        if ($g !== '' && $d !== '' && !empty($m['admins']["$c|$g|$d"])) $out[] = array('key' => "d|$c|$g|$d", 'level' => 'department', 'admins' => $m['admins']["$c|$g|$d"]);
        if ($g !== '' && !empty($m['admins']["$c|$g|"]))                 $out[] = array('key' => "g|$c|$g",     'level' => 'group',      'admins' => $m['admins']["$c|$g|"]);
        if (!empty($m['admins']["$c||"]))                                $out[] = array('key' => "c|$c",        'level' => 'company',    'admins' => $m['admins']["$c||"]);
        return $out;
    }
}
if (!function_exists('org_presidents_of')) {
    function org_presidents_of($company)
    {
        $m = org_maps();
        $c = org_norm($company);
        return ($c !== '' && isset($m['presidents'][$c])) ? $m['presidents'][$c] : array();
    }
}

// ---------------------------------------------------------------------------
// ONE SPELLING PER VALUE.  "Bounty Plus Inc." / "BOUNTY PLUS INC." / "bounty  plus inc." are the same value.
// The spelling used the most in the Account Mapping is the canonical one; new values are upper-cased
// (Account Type: Title Case) so the same name can never be typed in two different ways.
// ---------------------------------------------------------------------------
if (!function_exists('org_canon_lists')) {
    function org_canon_lists($pdo = null, $reload = false)
    {
        static $cache = null;
        if ($cache !== null && !$reload) return $cache;
        $pdo = $pdo ?: org_set_pdo();
        $cache = array('account_type' => array(), 'company' => array(), 'group_name' => array(), 'department' => array());
        if (!$pdo) return $cache;
        foreach (array_keys($cache) as $f) {
            $variants = array();   // norm => [spelling => count]
            $add = function ($v, $n) use (&$variants) {
                $v = trim(preg_replace('/\s+/', ' ', (string)$v));
                if ($v === '') return;
                $k = org_norm($v);
                $variants[$k][$v] = (isset($variants[$k][$v]) ? $variants[$k][$v] : 0) + (int)$n;
            };
            try {
                $q = $pdo->query("SELECT MIN(TRIM(`$f`)) AS v, COUNT(*) AS n FROM account_emails
                                  WHERE `$f` IS NOT NULL AND TRIM(`$f`) <> '' GROUP BY BINARY TRIM(`$f`)");
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $add($r['v'], $r['n']); }
            } catch (Throwable $e) {}
            if ($f === 'company') {   // companies that only exist in the President / BU Admin mapping
                try {
                    foreach ($pdo->query("SELECT company FROM org_company_presidents UNION SELECT company FROM org_unit_admins")->fetchAll(PDO::FETCH_COLUMN) as $c) { $add($c, 0); }
                } catch (Throwable $e) {}
            }
            foreach ($variants as $k => $sp) {
                $list = array();
                foreach ($sp as $spelling => $n) { $list[] = array($spelling, $n, preg_match_all('/[A-Z]/', $spelling)); }
                usort($list, function ($a, $b) {
                    if ($a[1] !== $b[1]) return $b[1] - $a[1];          // most used
                    if ($a[2] !== $b[2]) return $b[2] - $a[2];          // then more capitals
                    return strcmp($a[0], $b[0]);
                });
                $cache[$f][$k] = $list[0][0];
            }
        }
        return $cache;
    }
}
if (!function_exists('org_field_options')) {
    // values for the dropdowns, one spelling each
    function org_field_options($pdo, $field)
    {
        $lists = org_canon_lists($pdo);
        $vals = isset($lists[$field]) ? array_values($lists[$field]) : array();
        if ($field === 'account_type') {
            foreach (array('Corporate', 'Retail') as $d) { if (!isset($lists['account_type'][org_norm($d)])) $vals[] = $d; }
        }
        usort($vals, 'strnatcasecmp');
        return $vals;
    }
}
if (!function_exists('org_canonical')) {
    function org_canonical($pdo, $field, $value)
    {
        $v = trim(preg_replace('/\s+/', ' ', (string)$value));
        if ($v === '') return '';
        $lists = org_canon_lists($pdo);
        $k = org_norm($v);
        if (isset($lists[$field][$k])) return $lists[$field][$k];
        // a brand new value
        if ($field === 'account_type') {
            return function_exists('mb_convert_case') ? mb_convert_case(mb_strtolower($v, 'UTF-8'), MB_CASE_TITLE, 'UTF-8') : ucwords(strtolower($v));
        }
        return function_exists('mb_strtoupper') ? mb_strtoupper($v, 'UTF-8') : strtoupper($v);
    }
}