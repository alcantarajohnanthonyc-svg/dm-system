<?php
// email_mapping.php  -  Account Mapping (table: account_emails)

// Safe inclusions relative to script directory
$config_file = __DIR__ . '/config.php';
$main_file = __DIR__ . '/main.php';

if (file_exists($config_file)) {
    require_once $config_file;
}
if (file_exists($main_file)) {
    require_once $main_file;
}

$db_connection = null;
if (isset($pdo) && $pdo instanceof PDO) {
    $db_connection = $pdo;
} elseif (isset($conn) && $conn instanceof PDO) {
    $db_connection = $conn;
}

// 0a. Add the group / reporting-line columns if they do not exist yet (safe to run every time)
if ($db_connection) {
    try {
        $existing_cols = $db_connection->query("SHOW COLUMNS FROM account_emails")->fetchAll(PDO::FETCH_COLUMN);
        $new_cols = [
            'employee_status'            => "VARCHAR(20) NOT NULL DEFAULT 'active'",
            'account_type'               => "VARCHAR(50) NULL",
            'company'                    => "VARCHAR(150) NULL",
            'group_name'                 => "VARCHAR(150) NULL",
            'department'                 => "VARCHAR(150) NULL",
            'president'                  => "VARCHAR(255) NULL",
            'president_email'            => "VARCHAR(255) NULL",
            'section_head'               => "VARCHAR(255) NULL",
            'section_head_email'         => "VARCHAR(255) NULL",
            'bu_head'                    => "VARCHAR(255) NULL",
            'bu_head_email'              => "VARCHAR(255) NULL",
            'bu_admin_coordinator'       => "VARCHAR(255) NULL",
            'bu_admin_coordinator_email' => "VARCHAR(255) NULL",
            'other_cc'                   => "VARCHAR(500) NULL",
        ];
        foreach ($new_cols as $col_name => $col_def) {
            if (!in_array($col_name, $existing_cols, true)) {
                $db_connection->exec("ALTER TABLE account_emails ADD COLUMN `{$col_name}` {$col_def}");
            }
        }
        // company column was just created: fill it from the debit memos once
        if (!in_array('company', $existing_cols, true)) {
            try {
                $db_connection->exec("UPDATE account_emails ae
                    JOIN (SELECT TRIM(account_number) AS acc, MAX(TRIM(company)) AS company FROM debit_memos
                          WHERE company IS NOT NULL AND TRIM(company) <> '' GROUP BY TRIM(account_number)) dm ON TRIM(ae.account_number) = dm.acc
                    SET ae.company = dm.company WHERE ae.company IS NULL OR TRIM(ae.company) = ''");
            } catch (Exception $e) { /* debit_memos not available: set the company manually */ }
        }
    } catch (Exception $e) {
        // table missing or no ALTER permission: run the ALTER TABLE manually
    }
}

require_once __DIR__ . '/org_mapping.php';

// Data for the Companies / Groups & Departments tabs
if (!function_exists('org_load_view')) {
    function org_load_view(PDO $pdo)
    {
        $view = array('companies' => array(), 'presidents' => array(), 'admins' => array(), 'no_company' => 0, 'mismatch' => array());
        $touch = function (&$view, $c, $g, $d, $n) {
            $nc = org_norm($c); $ng = org_norm($g); $nd = org_norm($d);
            if (!isset($view['companies'][$nc])) $view['companies'][$nc] = array('label' => $c, 'n' => 0, 'groups' => array());
            $view['companies'][$nc]['n'] += $n;
            if ($g === '' && $d === '' && $n === 0) return;
            if (!isset($view['companies'][$nc]['groups'][$ng])) $view['companies'][$nc]['groups'][$ng] = array('label' => $g, 'n' => 0, 'depts' => array());
            $view['companies'][$nc]['groups'][$ng]['n'] += $n;
            if ($d !== '' || $n > 0) {
                if (!isset($view['companies'][$nc]['groups'][$ng]['depts'][$nd])) $view['companies'][$nc]['groups'][$ng]['depts'][$nd] = array('label' => $d, 'n' => 0);
                $view['companies'][$nc]['groups'][$ng]['depts'][$nd]['n'] += $n;
            }
        };
        try {
            $q = $pdo->query("SELECT TRIM(COALESCE(company,'')) AS c, TRIM(COALESCE(group_name,'')) AS g, TRIM(COALESCE(department,'')) AS d, COUNT(*) AS n
                              FROM account_emails
                              GROUP BY TRIM(COALESCE(company,'')), TRIM(COALESCE(group_name,'')), TRIM(COALESCE(department,''))
                              ORDER BY 1, 2, 3");
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($r['c'] === '') $view['no_company'] += (int)$r['n'];
                $touch($view, $r['c'], $r['g'], $r['d'], (int)$r['n']);
            }
            // accounts whose Company in the mapping is a different company than on the debit memo (letter case does not count)
            try {
                $mq = $pdo->query("SELECT TRIM(ae.account_number) AS acc, TRIM(ae.company) AS mc, MAX(TRIM(dm.company)) AS dc
                                   FROM account_emails ae INNER JOIN debit_memos dm ON TRIM(dm.account_number) = TRIM(ae.account_number)
                                   WHERE TRIM(COALESCE(ae.company,'')) <> '' AND TRIM(COALESCE(dm.company,'')) <> ''
                                   GROUP BY TRIM(ae.account_number), TRIM(ae.company)");
                foreach ($mq->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    if (org_norm($r['mc']) !== org_norm($r['dc'])) $view['mismatch'][] = $r;
                }
            } catch (Throwable $e) {}
            foreach ($pdo->query("SELECT * FROM org_company_presidents ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $view['presidents'][org_norm($r['company'])][] = array('name' => trim((string)$r['president_name']), 'email' => trim((string)$r['president_email']));
                $touch($view, trim($r['company']), '', '', 0);
            }
            foreach ($pdo->query("SELECT * FROM org_unit_admins ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = org_norm($r['company']) . '|' . org_norm($r['group_name']) . '|' . org_norm($r['department']);
                $view['admins'][$k][] = array('name' => trim((string)$r['admin_name']), 'email' => trim((string)$r['admin_email']));
                $touch($view, trim($r['company']), trim($r['group_name']), trim($r['department']), 0);
            }
        } catch (Throwable $e) {
            $view['error'] = $e->getMessage();
        }
        // sort by label, "(no company)" last
        uasort($view['companies'], function ($a, $b) {
            if ($a['label'] === '' xor $b['label'] === '') return $a['label'] === '' ? 1 : -1;
            return strcasecmp($a['label'], $b['label']);
        });
        foreach ($view['companies'] as &$co) {
            uasort($co['groups'], function ($a, $b) { return strcasecmp($a['label'], $b['label']); });
            foreach ($co['groups'] as &$gr) { uasort($gr['depts'], function ($a, $b) { return strcasecmp($a['label'], $b['label']); }); }
            unset($gr);
        }
        unset($co);
        return $view;
    }
}
if (!function_exists('org_chips')) {
    function org_chips(array $rows)
    {
        if (!$rows) return '<span class="text-amber-600 text-[11px] font-semibold">Not set</span>';
        $h = '';
        foreach ($rows as $r) {
            $h .= '<span class="inline-flex flex-col mr-1.5 mb-1 px-2 py-1 bg-gray-50 border border-gray-200 rounded-lg align-top">'
                . '<span class="text-[11px] font-semibold text-gray-800">' . org_h($r['name'] !== '' ? $r['name'] : $r['email']) . '</span>'
                . ($r['name'] !== '' ? '<span class="text-[10px] text-gray-500">' . org_h($r['email']) . '</span>' : '')
                . '</span>';
        }
        return $h;
    }
}
if (!function_exists('org_payload')) {
    function org_payload($kind, $title, $hint, $company, $group, $dept, array $rows)
    {
        return org_h(json_encode(array('kind' => $kind, 'title' => $title, 'hint' => $hint, 'company' => $company, 'group_name' => $group, 'department' => $dept, 'rows' => array_values($rows))));
    }
}
if (!function_exists('org_redirect')) {
    function org_redirect($tab, array $extra)
    {
        $qs = array();
        $ret = (string)(isset($_POST['return_qs']) ? $_POST['return_qs'] : '');
        if ($ret !== '' && preg_match('/^[A-Za-z0-9_=&%+.\-\[\]]*$/', $ret)) parse_str($ret, $qs);
        unset($qs['org_saved'], $qs['org_units'], $qs['org_import'], $qs['success'], $qs['updated'], $qs['deleted'], $qs['synced'], $qs['bulk'], $qs['imported']);
        $qs['tab'] = $tab;
        header('Location: ' . strtok($_SERVER['PHP_SELF'], '?') . '?' . http_build_query(array_merge($qs, $extra)));
        exit;
    }
}

// ---- tab bar -------------------------------------------------------------------------------
if (!function_exists('org_render_tabs')) {
    function org_render_tabs($tab)
    {
        $tabs = array('accounts' => 'Accounts', 'companies' => 'Companies &amp; Presidents', 'units' => 'Groups &amp; Departments (BU Admin)');
        echo '<div class="max-w-7xl mx-auto mt-6 flex flex-wrap gap-1 border-b border-gray-200">';
        foreach ($tabs as $k => $lbl) {
            $on = ($tab === $k);
            echo '<a href="?tab=' . $k . '" class="px-4 py-2.5 text-xs font-bold rounded-t-xl border border-b-0 -mb-px '
               . ($on ? 'bg-white text-blue-700 border-gray-200' : 'bg-gray-50 text-gray-500 border-transparent hover:text-gray-800') . '">' . $lbl . '</a>';
        }
        echo '</div>';
    }
}

// ---- flash messages for the two org tabs ----------------------------------------------------
if (!function_exists('org_render_flash')) {
    function org_render_flash($error_message)
    {
        if (!empty($error_message)) {
            echo '<div class="mb-4 p-4 bg-red-50 border border-red-200 text-red-700 rounded-xl text-sm">' . org_h($error_message) . '</div>';
        }
        if (isset($_GET['org_units'])) {
            echo '<div class="mb-4 p-4 bg-green-50 border border-green-200 text-green-700 rounded-xl text-sm">BU Admin applied to <strong>' . intval($_GET['org_units']) . '</strong> group / department(s).</div>';
        } elseif (isset($_GET['org_saved'])) {
            echo '<div class="mb-4 p-4 bg-green-50 border border-green-200 text-green-700 rounded-xl text-sm">Saved. <strong>' . intval($_GET['org_saved']) . '</strong> email(s) are now set.</div>';
        }
        if (isset($_GET['org_import'])) {
            $p = array_map('intval', explode(',', (string)$_GET['org_import']) + array(0, 0, 0));
            echo '<div class="mb-4 p-4 bg-blue-50 border border-blue-200 text-blue-700 rounded-xl text-sm">Imported from the accounts: <strong>' . $p[0] . '</strong> President(s), <strong>' . $p[1] . '</strong> BU Admin(s). '
               . ($p[2] > 0 ? '<strong>' . $p[2] . '</strong> account(s) have no Company and were skipped (set their Company in the Accounts tab).' : '') . '</div>';
        }
    }
}

// ---- COMPANIES tab ----------------------------------------------------------------------------
if (!function_exists('org_render_companies')) {
    function org_render_companies(array $view, $q, $error_message)
    {
        echo '<div class="bg-white shadow-lg rounded-2xl p-6 border border-gray-100 max-w-7xl mx-auto rounded-tl-none">';
        echo '<div class="mb-5 flex flex-col md:flex-row justify-between items-start md:items-center gap-3">';
        echo '<div><h2 class="text-xl font-bold text-gray-900">Companies &amp; Presidents</h2>'
           . '<p class="text-xs text-gray-500 mt-1">Set the President(s) once per company. A company can have more than one President; all of them receive the company report.</p></div>';
        echo '<form method="POST" onsubmit="return confirm(\'Copy the President / BU Admin that are currently typed in the accounts into these tabs? Existing entries are kept, nothing is overwritten.\');">'
           . '<input type="hidden" name="action" value="import_org_from_accounts"><input type="hidden" name="return_qs" value="' . org_h(isset($_SERVER['QUERY_STRING']) ? $_SERVER['QUERY_STRING'] : '') . '">'
           . '<button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white font-medium py-2 px-3.5 rounded-xl text-xs transition shadow-sm">&#128260; Import existing President / BU Admin from accounts</button></form>';
        echo '</div>';

        org_render_flash($error_message);

        echo '<form method="GET" class="flex items-center gap-2 mb-4"><input type="hidden" name="tab" value="companies">'
           . '<input type="text" name="q" value="' . org_h($q) . '" placeholder="Search company or President..." class="text-xs border border-gray-300 rounded-xl px-3 py-2 w-full max-w-xs focus:outline-none focus:ring-2 focus:ring-blue-500">'
           . '<button class="bg-gray-800 text-white text-xs font-semibold rounded-xl px-4 py-2">Search</button>'
           . ($q !== '' ? '<a href="?tab=companies" class="text-xs text-gray-500 underline">Reset</a>' : '') . '</form>';

        if ($view['no_company'] > 0) {
            echo '<div class="mb-4 px-4 py-3 bg-amber-50 border border-amber-200 text-amber-800 rounded-xl text-xs"><strong>' . number_format($view['no_company']) . '</strong> account(s) have no Company yet. '
               . 'Press <em>Sync Accounts</em> in the Accounts tab to pull the company from the debit memos, or use <em>Bulk Assign</em>.</div>';
        }

        if (!empty($view['mismatch'])) {
            echo '<details class="mb-4 border border-amber-200 bg-amber-50 rounded-xl"><summary class="px-4 py-3 text-xs text-amber-800 font-semibold cursor-pointer">'
               . number_format(count($view['mismatch'])) . ' account(s) have a different Company in the Account Mapping than on the debit memo. The Account Mapping is used everywhere (click to see)</summary>'
               . '<div class="px-4 pb-3 overflow-x-auto"><table class="min-w-full text-xs"><thead class="text-amber-900 uppercase"><tr><th class="text-left py-1 pr-4">Account</th><th class="text-left py-1 pr-4">Company in Account Mapping</th><th class="text-left py-1">Company on the debit memo</th></tr></thead><tbody>';
            foreach (array_slice($view['mismatch'], 0, 200) as $r) {
                echo '<tr class="border-t border-amber-100"><td class="py-1 pr-4 font-mono">' . org_h($r['acc']) . '</td><td class="py-1 pr-4">' . org_h($r['mc']) . '</td><td class="py-1 text-gray-500">' . org_h($r['dc']) . '</td></tr>';
            }
            echo '</tbody></table>' . (count($view['mismatch']) > 200 ? '<p class="text-[11px] text-amber-700 mt-2">Showing the first 200.</p>' : '') . '</div></details>';
        }

        echo '<div class="overflow-x-auto border border-gray-200 rounded-2xl shadow-sm"><table class="min-w-full divide-y divide-gray-200 text-xs">';
        echo '<thead class="bg-gray-50 text-gray-600 font-semibold uppercase"><tr><th class="px-5 py-3 text-left">Company</th><th class="px-5 py-3 text-right">Accounts</th><th class="px-5 py-3 text-left">President(s)</th><th class="px-5 py-3 text-center">Actions</th></tr></thead><tbody class="bg-white divide-y divide-gray-100 text-gray-700">';
        $shown = 0;
        foreach ($view['companies'] as $nc => $co) {
            $pres = isset($view['presidents'][$nc]) ? $view['presidents'][$nc] : array();
            if ($q !== '') {
                $hay = strtolower($co['label'] . ' ' . implode(' ', array_map(function ($p) { return $p['name'] . ' ' . $p['email']; }, $pres)));
                if (strpos($hay, strtolower($q)) === false) continue;
            }
            $shown++;
            echo '<tr class="hover:bg-gray-50/50"><td class="px-5 py-3 font-bold text-gray-900">' . ($co['label'] === '' ? '<span class="text-gray-400 italic font-normal">(No company)</span>' : org_h($co['label'])) . '</td>';
            echo '<td class="px-5 py-3 text-right font-mono">' . number_format($co['n']) . '</td>';
            echo '<td class="px-5 py-3">' . ($co['label'] === '' ? '<span class="text-gray-400">—</span>' : org_chips($pres)) . '</td>';
            echo '<td class="px-5 py-3 text-center">';
            if ($co['label'] !== '') {
                echo '<button type="button" data-org="' . org_payload('president', 'President(s) - ' . $co['label'], 'Every President listed here receives the report of this whole company.', $co['label'], '', '', $pres)
                   . '" onclick="orgOpen(this)" class="text-blue-600 hover:text-blue-900 font-semibold">' . ($pres ? 'Edit' : 'Set President') . '</button>';
            }
            echo '</td></tr>';
        }
        if ($shown === 0) echo '<tr><td colspan="4" class="px-6 py-10 text-center text-gray-400 italic">No companies found. Press "Sync Accounts" in the Accounts tab first.</td></tr>';
        echo '</tbody></table></div></div>';
    }
}

// ---- GROUPS & DEPARTMENTS tab ----------------------------------------------------------------
if (!function_exists('org_render_units')) {
    function org_render_units(array $view, $q, $fcompany, $only_unset, $error_message)
    {
        echo '<div class="bg-white shadow-lg rounded-2xl p-6 border border-gray-100 max-w-7xl mx-auto rounded-tl-none">';
        echo '<div class="mb-5"><h2 class="text-xl font-bold text-gray-900">Groups &amp; Departments &mdash; BU Admin</h2>'
           . '<p class="text-xs text-gray-500 mt-1">Order of coverage: A BU Admin sees <strong>everything under the level where he/she is set</strong>: Department = that department only, Group = all its departments, Whole company = all groups and departments. For a resigned / no-email employee the email goes to the nearest BU Admin (department, then group, then company). '
           . 'Tick several rows and press <em>Set BU Admin for selected</em> to set the same BU Admin on all of them at once.</p></div>';

        org_render_flash($error_message);

        echo '<form method="GET" class="flex flex-wrap items-center gap-2 mb-4"><input type="hidden" name="tab" value="units">';
        echo '<select name="company" onchange="this.form.submit()" class="text-xs border border-gray-300 rounded-xl px-3 py-2 bg-white"><option value="">All companies</option>';
        foreach ($view['companies'] as $nc => $co) {
            echo '<option value="' . org_h($nc) . '"' . ($fcompany === $nc ? ' selected' : '') . '>' . ($co['label'] === '' ? '(No company)' : org_h($co['label'])) . '</option>';
        }
        echo '</select>';
        echo '<input type="text" name="q" value="' . org_h($q) . '" placeholder="Search group, department or BU Admin..." class="text-xs border border-gray-300 rounded-xl px-3 py-2 w-full max-w-xs focus:outline-none focus:ring-2 focus:ring-blue-500">';
        echo '<label class="inline-flex items-center gap-1.5 text-xs text-gray-700"><input type="checkbox" name="unset" value="1"' . ($only_unset ? ' checked' : '') . ' onchange="this.form.submit()"> Only without BU Admin</label>';
        echo '<button class="bg-gray-800 text-white text-xs font-semibold rounded-xl px-4 py-2">Search</button>';
        echo '<a href="?tab=units" class="text-xs text-gray-500 underline">Reset</a></form>';

        echo '<div id="orgSelBar" class="hidden sticky top-2 z-30 mb-3 flex items-center justify-between bg-purple-50 border border-purple-200 rounded-xl px-4 py-2 text-xs text-purple-800 shadow">'
           . '<span><strong id="orgSelCount">0</strong> group / department selected</span><span class="flex gap-2">'
           . '<button type="button" onclick="orgOpenBulk()" class="bg-purple-600 hover:bg-purple-700 text-white font-medium py-1.5 px-3 rounded-lg transition">Set BU Admin for selected</button>'
           . '<button type="button" onclick="orgClearSel()" class="bg-white border border-purple-200 text-purple-700 font-medium py-1.5 px-3 rounded-lg hover:bg-purple-100 transition">Clear</button></span></div>';

        $needle = strtolower($q);
        $names = function ($rows) { return implode(' ', array_map(function ($p) { return $p['name'] . ' ' . $p['email']; }, $rows)); };
        $cb = function ($company, $group, $dept, $label, $level) {
            $unit = org_h(json_encode(array('company' => $company, 'group_name' => $group, 'department' => $dept, 'label' => $label)));
            return '<td class="px-3 py-2.5 text-center"><input type="checkbox" class="org-unit-check cursor-pointer" data-level="' . $level . '" data-unit="' . $unit . '" onclick="orgSelChanged()"></td>';
        };
        $rows_out = 0;
        foreach ($view['companies'] as $nc => $co) {
            if ($fcompany !== '' && $fcompany !== $nc) continue;
            $co_adm = isset($view['admins']["$nc||"]) ? $view['admins']["$nc||"] : array();
            $block = '';
            foreach ($co['groups'] as $ng => $gr) {
                $g_adm = ($ng !== '' && isset($view['admins']["$nc|$ng|"])) ? $view['admins']["$nc|$ng|"] : array();
                $g_eff = $g_adm ?: $co_adm;
                $g_has_visible_dept = false;
                $d_html = '';
                foreach ($gr['depts'] as $nd => $dp) {
                    $d_adm = ($ng !== '' && $nd !== '' && isset($view['admins']["$nc|$ng|$nd"])) ? $view['admins']["$nc|$ng|$nd"] : array();
                    $effective = $d_adm ?: $g_eff;
                    if ($only_unset && $effective) continue;
                    if ($needle !== '' && strpos(strtolower($gr['label'] . ' ' . $dp['label'] . ' ' . $names(array_merge($d_adm, $g_adm))), $needle) === false) continue;
                    $g_has_visible_dept = true;
                    $can_set = ($ng !== '' && $dp['label'] !== '');
                    $d_html .= '<tr class="hover:bg-gray-50/50">' . ($can_set ? $cb($co['label'], $gr['label'], $dp['label'], $gr['label'] . ' / ' . $dp['label'], 'dept') : '<td></td>')
                            . '<td class="pl-8 pr-5 py-2.5 text-gray-800">&#8627; ' . ($dp['label'] === '' ? '<span class="italic text-gray-400">(No department)</span>' : org_h($dp['label'])) . '</td>'
                            . '<td class="px-5 py-2.5 text-right font-mono">' . number_format($dp['n']) . '</td><td class="px-5 py-2.5"><span class="text-[10px] font-bold text-gray-400 uppercase">Department</span></td><td class="px-5 py-2.5">';
                    if ($d_adm) { $d_html .= org_chips($d_adm); }
                    elseif ($g_adm) { $d_html .= '<span class="text-[10px] text-gray-400 italic block mb-0.5">covered by the Group BU Admin:</span>' . org_chips($g_adm); }
                    elseif ($co_adm) { $d_html .= '<span class="text-[10px] text-gray-400 italic block mb-0.5">covered by the Company BU Admin:</span>' . org_chips($co_adm); }
                    else { $d_html .= org_chips(array()); }
                    $d_html .= '</td><td class="px-5 py-2.5 text-center">';
                    if ($can_set) {
                        $d_html .= '<button type="button" data-org="' . org_payload('bu_admin', 'BU Admin - ' . $gr['label'] . ' / ' . $dp['label'], 'Covers ONLY the department ' . $dp['label'] . '. (A Group / Company BU Admin also keeps seeing this department.)', $co['label'], $gr['label'], $dp['label'], $d_adm)
                                . '" onclick="orgOpen(this)" class="text-blue-600 hover:text-blue-900 font-semibold">' . ($d_adm ? 'Edit' : 'Set BU Admin') . '</button>';
                    }
                    $d_html .= '</td></tr>';
                }
                $g_visible = true;
                if ($only_unset && $g_eff) $g_visible = false;
                if ($needle !== '' && !$g_has_visible_dept && strpos(strtolower($gr['label'] . ' ' . $names($g_adm)), $needle) === false) $g_visible = false;
                if ($only_unset && !$g_eff && $gr['depts'] && !$g_has_visible_dept) $g_visible = false;
                if (!$g_visible && !$g_has_visible_dept) continue;
                $rows_out++;
                $g_html = '<tr class="bg-gray-50">' . ($ng !== '' ? $cb($co['label'], $gr['label'], '', $gr['label'] . ' (all departments)', 'group') : '<td></td>')
                        . '<td class="px-5 py-2.5 font-bold text-gray-900">' . ($gr['label'] === '' ? '<span class="italic text-gray-400 font-normal">(No group)</span>' : org_h($gr['label'])) . '</td>'
                        . '<td class="px-5 py-2.5 text-right font-mono font-semibold">' . number_format($gr['n']) . '</td>'
                        . '<td class="px-5 py-2.5"><span class="text-[10px] font-bold text-indigo-600 uppercase">' . ($ng !== '' ? 'Group &middot; all departments' : 'No group') . '</span></td><td class="px-5 py-2.5">';
                if ($g_adm) { $g_html .= org_chips($g_adm); }
                elseif ($co_adm) { $g_html .= '<span class="text-[10px] text-gray-400 italic block mb-0.5">covered by the Company BU Admin:</span>' . org_chips($co_adm); }
                else { $g_html .= org_chips(array()); }
                $g_html .= '</td><td class="px-5 py-2.5 text-center">';
                if ($ng !== '') {
                    $g_html .= '<button type="button" data-org="' . org_payload('bu_admin', 'BU Admin - ' . $gr['label'] . ' (all departments)', 'Covers ALL departments under the group ' . $gr['label'] . '.', $co['label'], $gr['label'], '', $g_adm)
                            . '" onclick="orgOpen(this)" class="text-blue-600 hover:text-blue-900 font-semibold">' . ($g_adm ? 'Edit' : 'Set BU Admin') . '</button>';
                }
                $g_html .= '</td></tr>';
                $block .= $g_html . $d_html;
            }

            // whole-company row (covers every group / department, including accounts with no group)
            $co_row = '';
            if ($co['label'] !== '' && $needle === '' && !($only_unset && $co_adm)) {
                $co_row = '<tr class="bg-indigo-50/70"><td></td><td class="px-5 py-3 font-bold text-indigo-900">Whole company <span class="font-normal text-indigo-700">(all groups &amp; departments, incl. accounts with no group)</span></td>'
                        . '<td class="px-5 py-3 text-right font-mono font-semibold">' . number_format($co['n']) . '</td><td class="px-5 py-3"><span class="text-[10px] font-bold text-indigo-700 uppercase">Company</span></td>'
                        . '<td class="px-5 py-3">' . org_chips($co_adm) . '</td><td class="px-5 py-3 text-center">'
                        . '<button type="button" data-org="' . org_payload('bu_admin', 'BU Admin - ' . $co['label'] . ' (whole company)', 'Covers EVERY group and department of this company, including accounts with no group.', $co['label'], '', '', $co_adm)
                        . '" onclick="orgOpen(this)" class="text-blue-600 hover:text-blue-900 font-semibold">' . ($co_adm ? 'Edit' : 'Set BU Admin') . '</button></td></tr>';
            }
            if ($block === '' && $co_row === '') continue;
            $pres = isset($view['presidents'][$nc]) ? $view['presidents'][$nc] : array();
            echo '<div class="mb-5 border border-gray-200 rounded-2xl overflow-hidden shadow-sm">';
            echo '<div class="px-5 py-3 bg-slate-800 text-white flex flex-wrap items-center justify-between gap-2"><div class="font-bold text-sm">'
               . ($co['label'] === '' ? '(No company)' : org_h($co['label'])) . ' <span class="font-normal text-slate-300 text-xs">&middot; ' . number_format($co['n']) . ' accounts</span></div>'
               . '<div class="text-[11px] text-slate-300">President(s): ' . ($pres ? org_h(implode(', ', array_map(function ($p) { return $p['name'] !== '' ? $p['name'] : $p['email']; }, $pres))) : '<span class="text-amber-300">not set (Companies tab)</span>') . '</div></div>';
            echo '<div class="overflow-x-auto"><table class="min-w-full divide-y divide-gray-100 text-xs"><thead class="bg-white text-gray-500 font-semibold uppercase"><tr>'
               . '<th class="px-3 py-2 text-center" title="Select all groups of this company"><input type="checkbox" class="cursor-pointer" onclick="orgSelAllGroups(this)"></th>'
               . '<th class="px-5 py-2 text-left">Group / Department</th><th class="px-5 py-2 text-right">Accounts</th><th class="px-5 py-2 text-left">Level</th><th class="px-5 py-2 text-left">BU Admin</th><th class="px-5 py-2 text-center">Actions</th></tr></thead>'
               . '<tbody class="divide-y divide-gray-100 text-gray-700">' . $co_row . $block . '</tbody></table></div></div>';
            $rows_out++;
        }
        if ($rows_out === 0) echo '<div class="px-6 py-10 text-center text-gray-400 italic border border-gray-200 rounded-2xl">Nothing to show. Make sure the accounts have a Company, Group and Department (Accounts tab &gt; Sync Accounts / Bulk Assign).</div>';
        echo '</div>';
    }
}

// ---- shared modal (President list / BU Admin list, single or bulk) + script -------------------
if (!function_exists('org_render_modal')) {
    function org_render_modal($tab)
    {
        ?>
<div id="orgModal" class="fixed inset-0 z-50 hidden bg-black/50 backdrop-blur-sm flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-xl w-full p-6 shadow-2xl border border-gray-100" style="max-height:90vh;overflow-y:auto;">
        <div class="flex justify-between items-center mb-1">
            <h3 id="orgTitle" class="text-sm font-bold text-gray-900 uppercase tracking-wider"></h3>
            <button type="button" onclick="orgClose()" class="text-gray-400 hover:text-gray-600 text-sm font-bold">&#10005;</button>
        </div>
        <p id="orgHint" class="text-[11px] text-gray-500 mb-4"></p>
        <form method="POST" action="">
            <input type="hidden" name="action" value="save_org_contacts">
            <input type="hidden" name="kind" id="orgKind">
            <input type="hidden" name="company" id="orgCompany">
            <input type="hidden" name="group_name" id="orgGroup">
            <input type="hidden" name="department" id="orgDept">
            <input type="hidden" name="return_qs" value="<?php echo org_h(isset($_SERVER['QUERY_STRING']) ? $_SERVER['QUERY_STRING'] : ''); ?>">
            <div id="orgUnitInputs"></div>
            <div id="orgBulkBox" class="hidden mb-4">
                <div id="orgUnitList" class="text-[11px] text-gray-700 bg-gray-50 border border-gray-200 rounded-xl p-2 max-h-28 overflow-y-auto mb-2"></div>
                <div class="flex flex-wrap gap-x-5 gap-y-1 text-xs text-gray-700">
                    <label class="inline-flex items-center gap-1.5"><input type="radio" name="mode" value="replace" checked> Replace the existing BU Admin of these rows</label>
                    <label class="inline-flex items-center gap-1.5"><input type="radio" name="mode" value="add"> Add to the existing BU Admin</label>
                </div>
            </div>
            <div class="grid grid-cols-12 gap-2 text-[10px] font-bold text-gray-400 uppercase mb-1"><div class="col-span-5">Name</div><div class="col-span-6">Email</div></div>
            <div id="orgRows" class="space-y-2 mb-3"></div>
            <button type="button" onclick="orgAddRow('', '')" class="text-xs font-semibold text-blue-600 hover:text-blue-800 mb-5">+ Add another</button>
            <p id="orgEmptyNote" class="text-[10px] text-gray-400 mb-4">Leave all rows empty to remove everyone from this level.</p>
            <div class="flex justify-end gap-2">
                <button type="button" onclick="orgClose()" class="bg-gray-100 hover:bg-gray-200 text-gray-700 font-medium py-2 px-4 rounded-xl text-xs transition">Cancel</button>
                <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white font-medium py-2 px-4 rounded-xl text-xs transition shadow-sm">Save</button>
            </div>
        </form>
    </div>
</div>
<script>
function orgAddRow(name, email) {
    var wrap = document.getElementById('orgRows');
    var row = document.createElement('div');
    row.className = 'grid grid-cols-12 gap-2 items-center';
    var cls = 'w-full px-3 py-2 bg-white border border-gray-300 rounded-xl text-xs focus:outline-none focus:ring-2 focus:ring-blue-500';
    var a = document.createElement('div'); a.className = 'col-span-5';
    var n = document.createElement('input'); n.type = 'text'; n.name = 'c_name[]'; n.placeholder = 'Full name'; n.className = cls; n.value = name || '';
    a.appendChild(n);
    var b = document.createElement('div'); b.className = 'col-span-6';
    var e = document.createElement('input'); e.type = 'email'; e.name = 'c_email[]'; e.placeholder = 'name@company.com'; e.className = cls; e.value = email || '';
    b.appendChild(e);
    var c = document.createElement('div'); c.className = 'col-span-1 text-center';
    var x = document.createElement('button'); x.type = 'button'; x.textContent = '\u2715'; x.className = 'text-red-500 hover:text-red-700 font-bold';
    x.onclick = function () { wrap.removeChild(row); };
    c.appendChild(x);
    row.appendChild(a); row.appendChild(b); row.appendChild(c);
    wrap.appendChild(row);
}
function orgResetBulk() {
    document.getElementById('orgUnitInputs').innerHTML = '';
    document.getElementById('orgBulkBox').classList.add('hidden');
    document.getElementById('orgEmptyNote').classList.remove('hidden');
}
function orgOpen(btn) {
    var d = JSON.parse(btn.getAttribute('data-org'));
    orgResetBulk();
    document.getElementById('orgTitle').textContent = d.title;
    document.getElementById('orgHint').textContent = d.hint;
    document.getElementById('orgKind').value = d.kind;
    document.getElementById('orgCompany').value = d.company;
    document.getElementById('orgGroup').value = d.group_name;
    document.getElementById('orgDept').value = d.department;
    document.getElementById('orgRows').innerHTML = '';
    (d.rows.length ? d.rows : [{name: '', email: ''}]).forEach(function (r) { orgAddRow(r.name, r.email); });
    document.getElementById('orgModal').classList.remove('hidden');
}
function orgClose() { document.getElementById('orgModal').classList.add('hidden'); }

// ---- bulk selection (Groups & Departments tab) ----
function orgChecked() { return Array.prototype.slice.call(document.querySelectorAll('.org-unit-check:checked')); }
function orgSelChanged() {
    var n = orgChecked().length;
    var c = document.getElementById('orgSelCount'), bar = document.getElementById('orgSelBar');
    if (c) c.textContent = n;
    if (bar) bar.classList.toggle('hidden', n === 0);
}
function orgClearSel() {
    document.querySelectorAll('.org-unit-check, thead input[type=checkbox]').forEach(function (c) { c.checked = false; });
    orgSelChanged();
}
function orgSelAllGroups(master) {
    var t = master.closest('table');
    t.querySelectorAll('.org-unit-check[data-level="group"]').forEach(function (c) { c.checked = master.checked; });
    orgSelChanged();
}
function orgOpenBulk() {
    var sel = orgChecked();
    if (!sel.length) return;
    orgResetBulk();
    document.getElementById('orgTitle').textContent = 'BU Admin for ' + sel.length + ' selected';
    document.getElementById('orgHint').textContent = 'The BU Admin you enter below is set on every selected group / department. A group covers all of its departments.';
    document.getElementById('orgKind').value = 'bu_admin';
    document.getElementById('orgCompany').value = '';
    document.getElementById('orgGroup').value = '';
    document.getElementById('orgDept').value = '';
    var box = document.getElementById('orgUnitInputs'), list = document.getElementById('orgUnitList');
    list.innerHTML = '';
    sel.forEach(function (c) {
        var raw = c.getAttribute('data-unit'), u = JSON.parse(raw);
        var h = document.createElement('input'); h.type = 'hidden'; h.name = 'units[]'; h.value = raw; box.appendChild(h);
        var line = document.createElement('div'); line.textContent = u.company + '  >  ' + u.label; list.appendChild(line);
    });
    document.getElementById('orgBulkBox').classList.remove('hidden');
    document.getElementById('orgEmptyNote').classList.add('hidden');
    document.getElementById('orgRows').innerHTML = '';
    orgAddRow('', '');
    document.getElementById('orgModal').classList.remove('hidden');
}
</script>
        <?php
    }
}

if ($db_connection) {
    org_set_pdo($db_connection);
    org_ensure_tables($db_connection);
}

// Split pasted account numbers (comma, semicolon, space or new line separated)
if (!function_exists('split_emails_or_tokens')) {
    function split_emails_or_tokens($raw)
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)$raw)), function ($v) { return $v !== ''; }));
    }
}

// Split "a@x.com; b@y.com, c@z.com" into a clean array of tokens
if (!function_exists('split_emails')) {
    function split_emails($raw)
    {
        $parts = preg_split('/[;,\s]+/', (string)$raw);
        return array_values(array_filter(array_map('trim', $parts), function ($v) { return $v !== ''; }));
    }
}

/**
 * Decide who receives the email for one account_emails row.
 *   Active employee   -> TO: employee               CC: other_cc (+ BU Admin & President if $cc_management)
 *   Resigned employee -> TO: BU Admin (fallback: President)   CC: President + other_cc
 * Returns ['to' => [...], 'cc' => [...], 'mode' => 'active'|'resigned'|'fallback']
 */
if (!function_exists('get_email_recipients')) {
    function get_email_recipients(array $row, $cc_management = false)
    {
        $employee  = trim($row['email_address'] ?? '');
        // President(s) = Company mapping, BU Admin(s) = Department mapping (else Group mapping).
        // Fallback while nothing is mapped yet: the old per-account columns.
        $org        = org_lookup($row);
        $legacy_adm = trim($row['bu_admin_coordinator_email'] ?? ($row['bu_admin_email'] ?? ''));
        $legacy_pre = trim($row['president_email'] ?? '');
        $bu_admins  = !empty($org['bu_admins'])  ? $org['bu_admins']  : ($legacy_adm !== '' ? [$legacy_adm] : []);
        $presidents = !empty($org['presidents']) ? $org['presidents'] : ($legacy_pre !== '' ? [$legacy_pre] : []);
        $others    = split_emails($row['other_cc'] ?? '');
        $resigned  = strtolower(trim($row['employee_status'] ?? 'active')) === 'resigned';

        if ($resigned) {
            $mode = 'resigned';
            $to   = !empty($bu_admins) ? $bu_admins : $presidents;
            $cc   = array_merge($presidents, $others);
        } else {
            $mode = ($employee !== '') ? 'active' : 'fallback';
            $to   = ($employee !== '') ? [$employee] : (!empty($bu_admins) ? $bu_admins : $presidents);
            $cc   = $cc_management ? array_merge($bu_admins, $presidents, $others) : $others;
        }

        // keep only valid addresses, no duplicates, and never repeat a TO address in CC
        $seen  = [];
        $clean = function (array $list) use (&$seen) {
            $out = [];
            foreach ($list as $addr) {
                $addr = trim($addr);
                $key  = strtolower($addr);
                if ($addr !== '' && !isset($seen[$key]) && filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                    $seen[$key] = true;
                    $out[] = $addr;
                }
            }
            return $out;
        };
        $to = $clean($to);
        $cc = $clean($cc);

        return ['to' => $to, 'cc' => $cc, 'mode' => $mode];
    }
}

// Convenience: look up by account number (use this from your other email pages)
if (!function_exists('get_recipients_by_account')) {
    function get_recipients_by_account(PDO $pdo, $account_number, $cc_management = false)
    {
        $stmt = $pdo->prepare("SELECT * FROM account_emails WHERE TRIM(account_number) = TRIM(?) LIMIT 1");
        $stmt->execute([$account_number]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? get_email_recipients($row, $cc_management) : ['to' => [], 'cc' => [], 'mode' => 'not_found'];
    }
}

// Shared form fields for the Add / Edit modals ($p = id prefix: 'add_' or 'edit_')
if (!function_exists('render_mapping_fields')) {
    // Dropdown of the existing values (one spelling each) + "Add new". The real value lives in a hidden input.
    function org_field_select($name, $id, array $options, $none_label = '-- None --')
    {
        $cls = 'w-full px-3 py-2 bg-white border border-gray-300 rounded-xl text-xs text-gray-900 focus:outline-none focus:ring-2 focus:ring-blue-500';
        $h = '<div class="orgfield" data-id="' . $id . '"><select class="' . $cls . '" onchange="orgSelChange(this)"><option value="">' . htmlspecialchars($none_label) . '</option>';
        foreach ($options as $o) { $h .= '<option value="' . htmlspecialchars($o, ENT_QUOTES) . '">' . htmlspecialchars($o) . '</option>'; }
        $h .= '<option value="__new__">+ Add new...</option></select>'
            . '<input type="text" class="orgnew hidden mt-1 ' . $cls . '" placeholder="Type the new value" oninput="orgNewInput(this)">'
            . '<input type="hidden" name="' . $name . '" id="' . $id . '"></div>';
        return $h;
    }

    function render_mapping_fields($p)
    {
        global $org_opts;
        $inp = 'w-full px-3 py-2 bg-white border border-gray-300 rounded-xl text-xs text-gray-900 focus:outline-none focus:ring-2 focus:ring-blue-500';
        $lbl = 'block text-xs font-semibold text-gray-600 mb-1';
        $field = function ($name, $label, $type = 'text', $ph = '', $req = false, $span = false, $list = '') use ($p, $inp, $lbl) {
            return '<div' . ($span ? ' class="sm:col-span-2"' : '') . '><label class="' . $lbl . '" for="' . $p . $name . '">' . $label . '</label>'
                 . '<input type="' . $type . '" name="' . $name . '" id="' . $p . $name . '" placeholder="' . htmlspecialchars($ph) . '"' . ($req ? ' required' : '')
                 . ($list !== '' ? ' list="' . $list . '" autocomplete="off"' : '')
                 . ' class="' . $inp . '"></div>';
        };
        echo '<div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-5">';
        echo '<div class="sm:col-span-2 text-[11px] font-bold text-gray-400 uppercase tracking-wider">Account &amp; Employee</div>';
        echo $field('account_number', 'Account Number', 'text', 'e.g. 1000040712', true);
        echo $field('full_name', 'Full Name', 'text', 'e.g. John Doe');
        echo $field('employee_id', 'Employee ID', 'text', 'e.g. EMP12345');
        echo $field('email_address', 'Employee Email', 'email', 'client@company.com');
        echo $field('mobile_number', 'Mobile Number', 'text', '09123456789');
        echo '<div><label class="' . $lbl . '">Account Type</label>' . org_field_select('account_type', $p . 'account_type', $org_opts['account_type']) . '</div>';
        echo '<div><label class="' . $lbl . '" for="' . $p . 'employee_status">Employee Status</label>'
           . '<select name="employee_status" id="' . $p . 'employee_status" class="' . $inp . '">'
           . '<option value="active">Active</option><option value="resigned">Resigned</option></select></div>';
        echo '<div class="sm:col-span-2 text-[11px] font-bold text-gray-400 uppercase tracking-wider pt-1">Company, Group &amp; Department</div>';
        echo '<div class="sm:col-span-2"><label class="' . $lbl . '">Company</label>' . org_field_select('company', $p . 'company', $org_opts['company']) . '</div>';
        echo '<div><label class="' . $lbl . '">Group</label>' . org_field_select('group_name', $p . 'group_name', $org_opts['group_name']) . '</div>';
        echo '<div><label class="' . $lbl . '">Department</label>' . org_field_select('department', $p . 'department', $org_opts['department']) . '</div>';
        echo '<div class="sm:col-span-2 text-[11px] font-bold text-gray-400 uppercase tracking-wider pt-1">CC</div>';
        echo $field('other_cc', 'Other Personnel (CC)', 'text', 'comma or ; separated emails', false, true);
        echo '<p class="sm:col-span-2 text-[11px] text-gray-500 bg-blue-50 border border-blue-100 rounded-xl px-3 py-2">'
           . 'If status is <strong>Resigned</strong>, the email goes to the BU Admin set in the <strong>Groups &amp; Departments</strong> tab instead of the employee.</p>';
        echo '</div>';
    }
}

// Columns used by the form, CSV export, template and import (account_number is the key)
$data_fields = ['full_name', 'employee_id', 'email_address', 'mobile_number', 'account_type', 'company', 'group_name', 'department', 'employee_status', 'other_cc'];
$csv_columns = array_merge(['account_number'], $data_fields);

// CSV header names used by Export and the Template (Import accepts these AND the database names)
$csv_headers = [
    'account_number'             => 'account_number',
    'full_name'                  => 'full_name',
    'employee_id'                => 'employee_id',
    'email_address'              => 'email_address',
    'mobile_number'              => 'mobile_number',
    'account_type'               => 'ACCOUNT TYPE',
    'company'                    => 'COMPANY',
    'group_name'                 => 'GROUP',
    'department'                 => 'DEPARTMENT',
    'employee_status'            => 'employee_status',
    'other_cc'                   => 'other_cc',
];

// header text (lower case, single spaces) -> column name, for Import
$csv_normalize = function ($h) {
    $h = strtolower(trim(str_replace("\xEF\xBB\xBF", '', (string)$h)));
    return preg_replace('/\s+/', ' ', $h);
};
$csv_alias = [];
foreach ($csv_columns as $c) { $csv_alias[$csv_normalize($c)] = $c; }
foreach ($csv_headers as $c => $label) { $csv_alias[$csv_normalize($label)] = $c; }
foreach ([
    'status' => 'employee_status', 'employee status' => 'employee_status', 'other cc' => 'other_cc',
    'email' => 'email_address', 'employee email' => 'email_address',
    'account number' => 'account_number', 'account no' => 'account_number', 'account no.' => 'account_number', 'account #' => 'account_number', 'account' => 'account_number',
    'full name' => 'full_name', 'name' => 'full_name', 'employee name' => 'full_name', 'employee id' => 'employee_id',
    'account type' => 'account_type', 'type' => 'account_type',
    'mobile' => 'mobile_number', 'mobile number' => 'mobile_number', 'mobile no' => 'mobile_number', 'email address' => 'email_address',
    // older exports of this page
    'president_name' => 'president', 'bu_admin_name' => 'bu_admin_coordinator', 'bu_admin_email' => 'bu_admin_coordinator_email',
] as $alias => $c) { $csv_alias[$alias] = $c; }
$search_cols = ['account_number', 'full_name', 'employee_id', 'email_address', 'mobile_number', 'account_type', 'company', 'group_name', 'department', 'president', 'president_email', 'section_head', 'section_head_email', 'bu_head', 'bu_head_email', 'bu_admin_coordinator', 'bu_admin_coordinator_email', 'other_cc'];

// 0. Handle CSV Export (Download Full Data)
if (isset($_GET['action']) && $_GET['action'] === 'export_csv') {
    if ($db_connection) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=account_mapping_export_' . date('Y-m-d') . '.csv');
        $output = fopen('php://output', 'w');
        fwrite($output, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows the characters correctly
        fputcsv($output, array_map(function ($c) use ($csv_headers) { return $csv_headers[$c]; }, $csv_columns));

        $stmt = $db_connection->query("SELECT " . implode(', ', $csv_columns) . " FROM account_emails");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $line = [];
            foreach ($csv_columns as $c) {
                $line[] = $row[$c] ?? '';
            }
            fputcsv($output, $line);
        }
        fclose($output);
        exit;
    }
}

// 0.1 Handle Download CSV Template
if (isset($_GET['action']) && $_GET['action'] === 'download_template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=account_mapping_template.csv');
    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, array_map(function ($c) use ($csv_headers) { return $csv_headers[$c]; }, $csv_columns));
    $samples = [
        ['account_number' => '1000040712', 'full_name' => 'John Doe', 'employee_id' => 'EMP12345', 'email_address' => 'client@company.com', 'mobile_number' => '09123456789',
         'account_type' => 'Corporate', 'company' => 'BOUNTY AGRO VENTURES', 'group_name' => 'AGRIBUSINESS', 'department' => 'FEEDMILL COMMERCIAL',
         'employee_status' => 'active', 'other_cc' => 'hr@company.com; finance@company.com'],
        ['account_number' => '1000040713', 'full_name' => 'Ana Reyes', 'employee_id' => 'EMP12346', 'email_address' => '', 'mobile_number' => '',
         'account_type' => 'Retail', 'company' => 'BOUNTY AGRO VENTURES', 'group_name' => 'AGRIBUSINESS', 'department' => 'GRAINS TRADING',
         'employee_status' => 'resigned', 'other_cc' => ''],
    ];
    foreach ($samples as $sample) {
        $line = [];
        foreach ($csv_columns as $c) { $line[] = $sample[$c] ?? ''; }
        fputcsv($output, $line);
    }
    fclose($output);
    exit;
}

// Handle Delete Action
if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['id'])) {
    $delete_id = intval($_GET['id']);
    if ($db_connection) {
        try {
            $stmtDel = $db_connection->prepare("DELETE FROM account_emails WHERE id = ?");
            $stmtDel->execute([$delete_id]);
            header("Location: " . strtok($_SERVER['PHP_SELF'], '?') . "?deleted=1");
            exit;
        } catch (Exception $e) {
            $error_message = "Error deleting record: " . $e->getMessage();
        }
    }
}

// 1. Handle Form Submissions (Save, Sync, Upload)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_mapping') {
        $record_id      = trim($_POST['record_id'] ?? '');
        $account_number = trim($_POST['account_number'] ?? '');
        $vals = [];
        foreach ($data_fields as $f) {
            $vals[$f] = trim($_POST[$f] ?? '');
        }
        if (!in_array($vals['employee_status'], ['active', 'resigned'], true)) {
            $vals['employee_status'] = 'active';
        }
        foreach (['account_type', 'company', 'group_name', 'department'] as $cf) { $vals[$cf] = org_canonical($db_connection, $cf, $vals[$cf]); }
        $vals['other_cc'] = implode('; ', split_emails($vals['other_cc']));

        $bad_email = '';
        foreach (['email_address'] as $ef) {
            if ($vals[$ef] !== '' && !filter_var($vals[$ef], FILTER_VALIDATE_EMAIL)) {
                $bad_email = $vals[$ef];
            }
        }
        foreach (split_emails($vals['other_cc']) as $tok) {
            if (!filter_var($tok, FILTER_VALIDATE_EMAIL)) {
                $bad_email = $tok;
            }
        }

        if ($account_number === '') {
            $error_message = "Please fill in the Account Number.";
        } elseif ($bad_email !== '') {
            $error_message = "Invalid email address: " . $bad_email;
        } elseif ($db_connection) {
            try {
                $set_sql = implode(', ', array_map(function ($f) { return "{$f} = ?"; }, $data_fields));
                $params  = array_values($vals);

                if ($record_id !== '') {
                    $stmtUpdate = $db_connection->prepare("UPDATE account_emails SET account_number = ?, {$set_sql} WHERE id = ?");
                    $stmtUpdate->execute(array_merge([$account_number], $params, [$record_id]));
                    header("Location: " . strtok($_SERVER['PHP_SELF'], '?') . "?updated=1");
                    exit;
                } else {
                    $stmtCheck = $db_connection->prepare("SELECT id FROM account_emails WHERE TRIM(account_number) = TRIM(?) LIMIT 1");
                    $stmtCheck->execute([$account_number]);
                    if ($stmtCheck->fetch()) {
                        $stmtUpdate = $db_connection->prepare("UPDATE account_emails SET {$set_sql} WHERE TRIM(account_number) = TRIM(?)");
                        $stmtUpdate->execute(array_merge($params, [$account_number]));
                    } else {
                        $cols = implode(', ', $data_fields);
                        $ph   = implode(', ', array_fill(0, count($data_fields), '?'));
                        $stmt = $db_connection->prepare("INSERT INTO account_emails (account_number, {$cols}, created_at) VALUES (?, {$ph}, NOW())");
                        $stmt->execute(array_merge([$account_number], $params));
                    }
                    header("Location: " . strtok($_SERVER['PHP_SELF'], '?') . "?success=1");
                    exit;
                }
            } catch (Exception $e) {
                $error_message = "Error saving mapping: " . $e->getMessage();
            }
        }
    } elseif ($action === 'sync_accounts') {
        if ($db_connection) {
            try {
                // 1. Insert missing accounts and pull assignee_name as full_name from debit_memos
                $sqlSync = "INSERT INTO account_emails (account_number, full_name, employee_id, email_address, mobile_number, created_at)
                            SELECT DISTINCT dm.account_number, COALESCE(dm.assignee_name, ''), '', '', '', NOW()
                            FROM debit_memos dm
                            WHERE TRIM(dm.account_number) NOT IN (SELECT TRIM(ae.account_number) FROM account_emails ae)";
                $countAdded = $db_connection->exec($sqlSync);

                // 2. Update empty full_names from debit_memos assignee_name if matching existing records
                $sqlUpdateNames = "UPDATE account_emails ae
                                    JOIN (
                                        SELECT dm.account_number, dm.assignee_name
                                        FROM debit_memos dm
                                        WHERE dm.assignee_name IS NOT NULL AND dm.assignee_name != ''
                                        ORDER BY dm.dm_id DESC
                                    ) latest_name ON TRIM(ae.account_number) = TRIM(latest_name.account_number)
                                    SET ae.full_name = latest_name.assignee_name
                                    WHERE (ae.full_name IS NULL OR ae.full_name = '' OR ae.full_name = 'N/A')";
                $db_connection->exec($sqlUpdateNames);

                // 3. Update mobile numbers from debit_memo_items
                $sqlUpdateMobiles = "UPDATE account_emails ae
                                    JOIN (
                                        SELECT dm.account_number, dmi.mobile_number
                                        FROM debit_memo_items dmi
                                        JOIN debit_memos dm ON dmi.dm_id = dm.dm_id
                                        WHERE dmi.mobile_number IS NOT NULL AND dmi.mobile_number != ''
                                        ORDER BY dmi.id DESC
                                    ) latest_mob ON TRIM(ae.account_number) = TRIM(latest_mob.account_number)
                                    SET ae.mobile_number = latest_mob.mobile_number
                                    WHERE ae.mobile_number IS NULL OR ae.mobile_number = ''";
                $db_connection->exec($sqlUpdateMobiles);

                // 4. Company: take it from the latest debit memo of the account (only where the mapping has none).
                //    It is written with the SAME spelling as the rest of the mapping (no upper / lower case variants).
                $coFilled = 0;
                try {
                    org_canon_lists($db_connection, true);
                    $emptyCo = $db_connection->query("SELECT ae.id,
                            (SELECT NULLIF(TRIM(d.company), '') FROM debit_memos d
                             WHERE TRIM(d.account_number) = TRIM(ae.account_number) AND NULLIF(TRIM(d.company), '') IS NOT NULL
                             ORDER BY d.dm_id DESC LIMIT 1) AS dmc
                        FROM account_emails ae
                        WHERE ae.company IS NULL OR TRIM(ae.company) = ''")->fetchAll(PDO::FETCH_ASSOC);
                    $upCo = $db_connection->prepare("UPDATE account_emails SET company = ? WHERE id = ?");
                    foreach ($emptyCo as $r) {
                        if ($r['dmc'] === null || $r['dmc'] === '') continue;
                        $upCo->execute([org_canonical($db_connection, 'company', $r['dmc']), $r['id']]);
                        $coFilled++;
                    }
                } catch (Exception $e) { /* company column not available */ }

                header("Location: " . strtok($_SERVER['PHP_SELF'], '?') . "?synced=" . intval($countAdded) . "&co=" . intval($coFilled));
                exit;
            } catch (Exception $e) {
                $error_message = "Error syncing accounts, names, and mobile numbers: " . $e->getMessage();
            }
        }
    } elseif ($action === 'bulk_assign') {
        $scope = $_POST['scope'] ?? 'selected';
        $bulk_fields = ['employee_status', 'account_type', 'company', 'group_name', 'department', 'other_cc'];
        $bvals = [];
        foreach ($bulk_fields as $f) {
            $bvals[$f] = trim($_POST[$f] ?? '');
        }
        foreach (['account_type', 'company', 'group_name', 'department'] as $cf) { $bvals[$cf] = org_canonical($db_connection, $cf, $bvals[$cf]); }
        if (!in_array($bvals['employee_status'], ['active', 'resigned'], true)) {
            $bvals['employee_status'] = '';
        }
        $bvals['other_cc'] = implode('; ', split_emails($bvals['other_cc']));

        $bad_email = '';
        foreach ([] as $ef) {
            if ($bvals[$ef] !== '' && !filter_var($bvals[$ef], FILTER_VALIDATE_EMAIL)) {
                $bad_email = $bvals[$ef];
            }
        }
        foreach (split_emails($bvals['other_cc']) as $tok) {
            if (!filter_var($tok, FILTER_VALIDATE_EMAIL)) {
                $bad_email = $tok;
            }
        }

        // only fields that were filled in are applied; blank = leave unchanged
        $apply = array_filter($bvals, function ($v) { return $v !== ''; });

        // which accounts to update
        $where = '';
        $wparams = [];
        if ($scope === 'selected') {
            $ids = array_values(array_filter(array_map('intval', explode(',', $_POST['bulk_ids'] ?? ''))));
            if (!empty($ids)) {
                $where = 'id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';
                $wparams = $ids;
            }
        } elseif ($scope === 'list') {
            $accs = array_values(array_unique(split_emails_or_tokens($_POST['account_list'] ?? '')));
            if (!empty($accs)) {
                $where = 'TRIM(account_number) IN (' . implode(', ', array_fill(0, count($accs), '?')) . ')';
                $wparams = $accs;
            }
        } elseif ($scope === 'filtered') {
            $f_search = trim($_POST['f_search'] ?? '');
            $f_status = $_POST['f_status'] ?? '';
            $conds = [];
            if ($f_search !== '') {
                $parts = [];
                foreach ($search_cols as $c) {
                    $parts[] = "{$c} LIKE ?";
                    $wparams[] = "%{$f_search}%";
                }
                $conds[] = '(' . implode(' OR ', $parts) . ')';
            }
            if (in_array($f_status, ['active', 'resigned'], true)) {
                $conds[] = 'employee_status = ?';
                $wparams[] = $f_status;
            }
            if (!empty($conds)) {
                $where = implode(' AND ', $conds);
            }
        }

        if (empty($apply)) {
            $error_message = "Bulk assign: fill in at least one field to apply.";
        } elseif ($bad_email !== '') {
            $error_message = "Invalid email address: " . $bad_email;
        } elseif ($where === '') {
            $error_message = "Bulk assign: no accounts to update. Select rows, paste account numbers, or search/filter first.";
        } elseif ($db_connection) {
            try {
                $stmtCnt = $db_connection->prepare("SELECT COUNT(*) FROM account_emails WHERE {$where}");
                $stmtCnt->execute($wparams);
                $matched = (int)$stmtCnt->fetchColumn();

                $set_sql = implode(', ', array_map(function ($f) { return "{$f} = ?"; }, array_keys($apply)));
                $stmtBulk = $db_connection->prepare("UPDATE account_emails SET {$set_sql} WHERE {$where}");
                $stmtBulk->execute(array_merge(array_values($apply), $wparams));

                header("Location: " . strtok($_SERVER['PHP_SELF'], '?') . "?bulk=" . $matched);
                exit;
            } catch (Exception $e) {
                $error_message = "Error in bulk assign: " . $e->getMessage();
            }
        }
    } elseif ($action === 'normalize_values') {
        // merge the same value written in different letter case / spacing into one spelling
        if ($db_connection) {
            try {
                $lists = org_canon_lists($db_connection, true);
                $changed = 0;
                foreach (['account_type', 'company', 'group_name', 'department'] as $nf) {
                    $q = $db_connection->query("SELECT MIN(TRIM(`$nf`)) AS v FROM account_emails WHERE `$nf` IS NOT NULL AND TRIM(`$nf`) <> '' GROUP BY BINARY TRIM(`$nf`)");
                    $up = $db_connection->prepare("UPDATE account_emails SET `$nf` = ? WHERE BINARY TRIM(`$nf`) = BINARY ?");
                    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $v) {
                        $canon = isset($lists[$nf][org_norm($v)]) ? $lists[$nf][org_norm($v)] : null;
                        if ($canon !== null && $canon !== $v) { $up->execute([$canon, $v]); $changed += $up->rowCount(); }
                    }
                }
                header("Location: " . strtok($_SERVER['PHP_SELF'], '?') . "?normalized=" . intval($changed));
                exit;
            } catch (Throwable $e) {
                $error_message = "Error fixing the spelling: " . $e->getMessage();
            }
        }
    } elseif ($action === 'save_org_contacts') {
        // Presidents of a company  |  BU Admins of a group (department = '') or of one department
        $kind      = (isset($_POST['kind']) && $_POST['kind'] === 'bu_admin') ? 'bu_admin' : 'president';
        $o_company = trim($_POST['company'] ?? '');
        $o_group   = trim($_POST['group_name'] ?? '');
        $o_dept    = trim($_POST['department'] ?? '');
        $c_names   = (array)($_POST['c_name'] ?? []);
        $c_emails  = (array)($_POST['c_email'] ?? []);
        $o_list = []; $o_seen = []; $o_bad = '';
        foreach ($c_emails as $i => $em) {
            $em = trim((string)$em);
            if ($em === '') continue;
            if (!filter_var($em, FILTER_VALIDATE_EMAIL)) { $o_bad = $em; break; }
            $k = strtolower($em);
            if (isset($o_seen[$k])) continue;
            $o_seen[$k] = true;
            $o_list[] = [trim((string)($c_names[$i] ?? '')), $em];
        }
        // bulk: the same BU Admin list for many groups / departments at once
        $o_units = [];
        foreach ((array)($_POST['units'] ?? []) as $ju) {
            $u = json_decode((string)$ju, true);
            if (is_array($u) && trim($u['company'] ?? '') !== '') {
                $o_units[] = [trim($u['company']), trim($u['group_name'] ?? ''), trim($u['department'] ?? '')];
            }
        }
        $o_mode = (($_POST['mode'] ?? 'replace') === 'add') ? 'add' : 'replace';

        if ($kind === 'bu_admin' && !empty($o_units)) {
            if ($o_bad !== '') {
                $error_message = "Invalid email address: " . $o_bad;
            } elseif (empty($o_list)) {
                $error_message = "Enter at least one BU Admin email for the selected rows.";
            } elseif ($db_connection) {
                try {
                    $db_connection->beginTransaction();
                    $del = $db_connection->prepare("DELETE FROM org_unit_admins WHERE TRIM(company) = ? AND TRIM(group_name) = ? AND TRIM(department) = ?");
                    $sel = $db_connection->prepare("SELECT LOWER(TRIM(admin_email)) FROM org_unit_admins WHERE TRIM(company) = ? AND TRIM(group_name) = ? AND TRIM(department) = ?");
                    $ins = $db_connection->prepare("INSERT INTO org_unit_admins (company, group_name, department, admin_name, admin_email, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
                    $done_units = [];
                    foreach ($o_units as $u) {
                        $uk = org_norm($u[0]) . '|' . org_norm($u[1]) . '|' . org_norm($u[2]);
                        if (isset($done_units[$uk])) continue;
                        $done_units[$uk] = true;
                        $have = [];
                        if ($o_mode === 'replace') {
                            $del->execute([$u[0], $u[1], $u[2]]);
                        } else {
                            $sel->execute([$u[0], $u[1], $u[2]]);
                            $have = array_flip($sel->fetchAll(PDO::FETCH_COLUMN));
                        }
                        foreach ($o_list as $r) {
                            if (isset($have[strtolower($r[1])])) continue;
                            $ins->execute([$u[0], $u[1], $u[2], $r[0], $r[1]]);
                        }
                    }
                    $db_connection->commit();
                    org_redirect('units', ['org_units' => count($done_units)]);
                } catch (Throwable $e) {
                    if ($db_connection->inTransaction()) $db_connection->rollBack();
                    $error_message = "Error saving: " . $e->getMessage();
                }
            }
        } elseif ($o_company === '' || ($kind === 'bu_admin' && $o_group === '' && $o_dept !== '')) {
            $error_message = "Company / Group is missing.";
        } elseif ($o_bad !== '') {
            $error_message = "Invalid email address: " . $o_bad;
        } elseif ($db_connection) {
            try {
                $db_connection->beginTransaction();
                if ($kind === 'president') {
                    $db_connection->prepare("DELETE FROM org_company_presidents WHERE TRIM(company) = ?")->execute([$o_company]);
                    $ins = $db_connection->prepare("INSERT INTO org_company_presidents (company, president_name, president_email, created_at) VALUES (?, ?, ?, NOW())");
                    foreach ($o_list as $r) { $ins->execute([$o_company, $r[0], $r[1]]); }
                } else {
                    $db_connection->prepare("DELETE FROM org_unit_admins WHERE TRIM(company) = ? AND TRIM(group_name) = ? AND TRIM(department) = ?")->execute([$o_company, $o_group, $o_dept]);
                    $ins = $db_connection->prepare("INSERT INTO org_unit_admins (company, group_name, department, admin_name, admin_email, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
                    foreach ($o_list as $r) { $ins->execute([$o_company, $o_group, $o_dept, $r[0], $r[1]]); }
                }
                $db_connection->commit();
                org_redirect($kind === 'president' ? 'companies' : 'units', ['org_saved' => count($o_list)]);
            } catch (Throwable $e) {
                if ($db_connection->inTransaction()) $db_connection->rollBack();
                $error_message = "Error saving: " . $e->getMessage();
            }
        }
    } elseif ($action === 'import_org_from_accounts') {
        // Copy what is currently typed per account into the new mapping (nothing is overwritten, duplicates are skipped)
        if ($db_connection) {
            try {
                $nP = 0; $nA = 0;
                $maps = org_maps(true);
                $insP = $db_connection->prepare("INSERT INTO org_company_presidents (company, president_name, president_email, created_at) VALUES (?, ?, ?, NOW())");
                $insA = $db_connection->prepare("INSERT INTO org_unit_admins (company, group_name, department, admin_name, admin_email, created_at) VALUES (?, ?, ?, ?, ?, NOW())");

                $q = $db_connection->query("SELECT DISTINCT TRIM(company) AS c, TRIM(COALESCE(president,'')) AS n, TRIM(president_email) AS e FROM account_emails
                                            WHERE TRIM(COALESCE(company,'')) <> '' AND TRIM(COALESCE(president_email,'')) <> ''");
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    foreach (split_emails($r['e']) as $em) {
                        if (!filter_var($em, FILTER_VALIDATE_EMAIL)) continue;
                        $k = org_norm($r['c']);
                        $dup = false;
                        foreach (($maps['presidents'][$k] ?? []) as $x) { if (strtolower($x['email']) === strtolower($em)) $dup = true; }
                        if ($dup) continue;
                        $insP->execute([$r['c'], $r['n'], $em]);
                        $maps['presidents'][$k][] = ['name' => $r['n'], 'email' => $em];
                        $nP++;
                    }
                }

                $q = $db_connection->query("SELECT DISTINCT TRIM(company) AS c, TRIM(group_name) AS g, TRIM(COALESCE(department,'')) AS d, TRIM(COALESCE(bu_admin_coordinator,'')) AS n, TRIM(bu_admin_coordinator_email) AS e
                                            FROM account_emails
                                            WHERE TRIM(COALESCE(company,'')) <> '' AND TRIM(COALESCE(group_name,'')) <> '' AND TRIM(COALESCE(bu_admin_coordinator_email,'')) <> ''");
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    foreach (split_emails($r['e']) as $em) {
                        if (!filter_var($em, FILTER_VALIDATE_EMAIL)) continue;
                        $k = org_norm($r['c']) . '|' . org_norm($r['g']) . '|' . org_norm($r['d']);
                        $dup = false;
                        foreach (($maps['admins'][$k] ?? []) as $x) { if (strtolower($x['email']) === strtolower($em)) $dup = true; }
                        if ($dup) continue;
                        $insA->execute([$r['c'], $r['g'], $r['d'], $r['n'], $em]);
                        $maps['admins'][$k][] = ['name' => $r['n'], 'email' => $em];
                        $nA++;
                    }
                }
                $noCo = (int)$db_connection->query("SELECT COUNT(*) FROM account_emails WHERE TRIM(COALESCE(company,'')) = '' AND (TRIM(COALESCE(president_email,'')) <> '' OR TRIM(COALESCE(bu_admin_coordinator_email,'')) <> '')")->fetchColumn();
                org_redirect('companies', ['org_import' => $nP . ',' . $nA . ',' . $noCo]);
            } catch (Throwable $e) {
                $error_message = "Error importing from accounts: " . $e->getMessage();
            }
        }
    } elseif ($action === 'upload_csv') {
        if (isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK) {
            $raw = @file_get_contents($_FILES['csv_file']['tmp_name']);
            if ($raw === false || trim($raw) === '') {
                $error_message = "The uploaded CSV file is empty.";
            } else {
                // --- make the file readable: encoding -> UTF-8, line endings, delimiter (Excel may save with ; or tab) ---
                $to_utf8 = function ($str, $from) {
                    if (function_exists('mb_convert_encoding')) return mb_convert_encoding($str, 'UTF-8', $from);
                    $r = @iconv($from, 'UTF-8//IGNORE', $str);
                    return $r === false ? $str : $r;
                };
                if (substr($raw, 0, 2) === "\xFF\xFE")      { $raw = $to_utf8(substr($raw, 2), 'UTF-16LE'); }
                elseif (substr($raw, 0, 2) === "\xFE\xFF")  { $raw = $to_utf8(substr($raw, 2), 'UTF-16BE'); }
                else {
                    if (substr($raw, 0, 3) === "\xEF\xBB\xBF") $raw = substr($raw, 3);
                    if (function_exists('mb_check_encoding') && !mb_check_encoding($raw, 'UTF-8')) $raw = $to_utf8($raw, 'Windows-1252');
                }
                $raw = str_replace(["\r\n", "\r"], "\n", $raw);
                $first = strtok($raw, "\n");
                $delim = ','; $best = substr_count((string)$first, ',');
                foreach ([';', "\t", '|'] as $d) {
                    $cnt = substr_count((string)$first, $d);
                    if ($cnt > $best) { $best = $cnt; $delim = $d; }
                }
                $handle = fopen('php://temp', 'r+');
                fwrite($handle, $raw);
                rewind($handle);

                // errors must not be swallowed: report them
                try { $db_connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); } catch (Throwable $e) {}

                $rowNum = 0; $upd = 0; $ins = 0; $skip = 0; $errs = [];
                $headerChecked = false;
                $colIndex = array_flip($csv_columns); // no header row: positional order of $csv_columns
                while (($data = fgetcsv($handle, 0, $delim)) !== FALSE) {
                    $rowNum++;
                    $nonEmpty = array_filter($data, function ($v) { return trim((string)$v) !== ''; });
                    if (empty($nonEmpty)) continue;   // blank line

                    // Header row: columns are matched by header name (GROUP, DEPARTMENT ... or the database names)
                    if (!$headerChecked) {
                        $headerChecked = true;
                        $map = [];
                        foreach ($data as $i => $h) {
                            $h = $csv_normalize($h);
                            if (isset($csv_alias[$h]) && !isset($map[$csv_alias[$h]])) $map[$csv_alias[$h]] = $i;
                        }
                        if (isset($map['account_number'])) { $colIndex = $map; continue; }
                        if (stripos((string)($data[0] ?? ''), 'account') !== false) {
                            $errs[] = "The header row was not recognised (no account_number column). Use the Template.";
                            break;
                        }
                    }

                    $acc_num = trim(trim((string)($data[$colIndex['account_number'] ?? 0] ?? '')), " \t\"'=");
                    if ($acc_num === '') { $skip++; continue; }
                    if (preg_match('/^\d+(\.\d+)?e\+?\d+$/i', $acc_num)) {
                        $skip++;
                        if (count($errs) < 5) $errs[] = "Row $rowNum: account number \"$acc_num\" was turned into scientific notation by Excel (format the column as Text)";
                        continue;
                    }

                    // only the columns present in the file with a value are written (blank cells keep the existing value)
                    $vals = [];
                    foreach ($data_fields as $f) {
                        if (!isset($colIndex[$f])) continue;
                        $v = trim((string)($data[$colIndex[$f]] ?? ''));
                        if (in_array($f, ['account_type', 'company', 'group_name', 'department'], true)) { $v = org_canonical($db_connection, $f, $v); }   // same spelling as the rest
                        if ($v !== '') $vals[$f] = $v;
                    }
                    if (isset($vals['employee_status'])) {
                        $st = strtolower($vals['employee_status']);
                        if (in_array($st, ['active', 'resigned'], true)) { $vals['employee_status'] = $st; } else { unset($vals['employee_status']); }
                    }
                    if (isset($vals['other_cc'])) {
                        $vals['other_cc'] = implode('; ', split_emails($vals['other_cc']));
                        if ($vals['other_cc'] === '') unset($vals['other_cc']);
                    }

                    try {
                        $stmtCheck = $db_connection->prepare("SELECT id FROM account_emails WHERE TRIM(account_number) = ? LIMIT 1");
                        $stmtCheck->execute([$acc_num]);
                        $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);
                        if ($existing) {
                            if (empty($vals)) { $skip++; continue; }
                            $set_sql = implode(', ', array_map(function ($f) { return "`{$f}` = ?"; }, array_keys($vals)));
                            $stmtUp = $db_connection->prepare("UPDATE account_emails SET {$set_sql} WHERE id = ?");
                            $stmtUp->execute(array_merge(array_values($vals), [$existing['id']]));
                            $upd++;
                        } else {
                            if (!isset($vals['employee_status'])) $vals['employee_status'] = 'active';
                            $cols = '`' . implode('`, `', array_keys($vals)) . '`';
                            $ph   = implode(', ', array_fill(0, count($vals), '?'));
                            $stmtIns = $db_connection->prepare("INSERT INTO account_emails (account_number, {$cols}, created_at) VALUES (?, {$ph}, NOW())");
                            $stmtIns->execute(array_merge([$acc_num], array_values($vals)));
                            $ins++;
                        }
                    } catch (Throwable $ex) {
                        $skip++;
                        if (count($errs) < 5) $errs[] = "Row $rowNum ($acc_num): " . $ex->getMessage();
                    }
                }
                fclose($handle);
                header("Location: " . strtok($_SERVER['PHP_SELF'], '?') . "?imported=" . ($upd + $ins)
                    . "&imp_upd=" . $upd . "&imp_ins=" . $ins . "&imp_skip=" . $skip
                    . (!empty($errs) ? "&imp_err=" . urlencode(substr(implode(' | ', $errs), 0, 700)) : ''));
                exit;
            }
        } else {
            $error_message = "Please upload a valid CSV file.";
        }
    }
}

$tab = (isset($_GET['tab']) && in_array($_GET['tab'], ['companies', 'units'], true)) ? $_GET['tab'] : 'accounts';

// 2. Backend database fetching logic with Search, Filter, Sorting & Pagination Options
$search_query  = trim($_GET['search'] ?? '');
$status_filter = $_GET['status'] ?? '';
if (!in_array($status_filter, ['active', 'resigned'], true)) {
    $status_filter = '';
}
$sort_col = $_GET['sort'] ?? 'id';
$sort_dir = strtoupper($_GET['dir'] ?? 'DESC');
$page = max(1, intval($_GET['page'] ?? 1));

// Handle rows per page selection (10, 25, 50, 100, or All)
$limit_input = $_GET['limit'] ?? '25';
if ($limit_input === 'all') {
    $limit = 999999; 
} else {
    $limit = intval($limit_input);
    if (!in_array($limit, [10, 25, 50, 100])) {
        $limit = 25;
    }
}
$offset = ($page - 1) * $limit;

// Validate sort columns and directions to prevent SQL injection
$allowed_cols = ['id', 'account_number', 'full_name', 'employee_id', 'email_address', 'mobile_number', 'employee_status', 'account_type', 'company', 'group_name', 'department', 'bu_admin_coordinator', 'president', 'created_at'];
if (!in_array($sort_col, $allowed_cols)) {
    $sort_col = 'id';
}
if ($sort_dir !== 'ASC' && $sort_dir !== 'DESC') {
    $sort_dir = 'DESC';
}

$email_records = [];
$total_records = 0;
$total_pages = 1;

try {
    if ($db_connection) {
        $conditions = [];
        $params = [];
        if ($search_query !== '') {
            $like = "%{$search_query}%";
            $search_cols = ['account_number', 'full_name', 'employee_id', 'email_address', 'mobile_number', 'account_type', 'company', 'group_name', 'department', 'president', 'president_email', 'section_head', 'section_head_email', 'bu_head', 'bu_head_email', 'bu_admin_coordinator', 'bu_admin_coordinator_email', 'other_cc'];
            $parts = [];
            foreach ($search_cols as $c) {
                $parts[] = "{$c} LIKE ?";
                $params[] = $like;
            }
            $conditions[] = '(' . implode(' OR ', $parts) . ')';
        }
        if ($status_filter !== '') {
            $conditions[] = "employee_status = ?";
            $params[] = $status_filter;
        }
        $whereSql = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

        // Get total records count for pagination
        $stmtCount = $db_connection->prepare("SELECT COUNT(*) FROM account_emails {$whereSql}");
        $stmtCount->execute($params);
        $total_records = $stmtCount->fetchColumn();
        $total_pages = max(1, ceil($total_records / $limit));

        // Ensure page doesn't exceed total pages
        if ($page > $total_pages) {
            $page = $total_pages;
            $offset = ($page - 1) * $limit;
        }

        // Fetch paginated records
        $stmtEmailRecords = $db_connection->prepare("SELECT * FROM account_emails {$whereSql} ORDER BY {$sort_col} {$sort_dir} LIMIT {$limit} OFFSET {$offset}");
        $stmtEmailRecords->execute($params);
        $email_records = $stmtEmailRecords->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Exception $e) {
    $email_records = [];
}

// Helper function to generate query strings for pagination and sorting
function getQueryUrl($params_to_change) {
    $current_params = $_GET;
    foreach ($params_to_change as $key => $value) {
        if ($value === null) {
            unset($current_params[$key]);
        } else {
            $current_params[$key] = $value;
        }
    }
    return '?' . http_build_query($current_params);
}

// Helper to display sorting indicator arrows
function getSortIcon($column, $current_col, $current_dir) {
    if ($current_col !== $column) {
        return '<span class="text-gray-300 ml-1">↕</span>';
    }
    return $current_dir === 'ASC' ? '<span class="text-blue-600 ml-1">↑</span>' : '<span class="text-blue-600 ml-1">↓</span>';
}

// 3. Guard clause
if (!empty($load_functions_only)) {
    return;
}

// Layout Rendering Block
ob_start();
?>

<?php org_render_tabs($tab); ?>
<?php if ($tab === 'accounts'): ?>
<?php
// dropdown values: one spelling per value (Company / Group / Department / Account Type)
$org_opts = ['account_type' => [], 'company' => [], 'group_name' => [], 'department' => []];
if ($db_connection) {
    foreach ($org_opts as $col => $_) { $org_opts[$col] = org_field_options($db_connection, $col); }
}
?>
<!-- ACCOUNT MAPPING VIEW CONTAINER -->
<div class="bg-white shadow-lg rounded-2xl p-6 border border-gray-100 max-w-7xl mx-auto mt-6">
    <!-- SHORTENED HEADER & ACTIONS BAR -->
    <div class="mb-6 flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
        <div>
            <h2 class="text-xl font-bold text-gray-900">Account Mapping</h2>
        </div>
        
        <!-- TOP CONSOLIDATED ACTION BUTTONS -->
        <div class="flex flex-wrap items-center gap-2">
            <!-- Add Mapping Button (Triggers Modal) -->
            <button type="button" onclick="openAddModal()" class="bg-blue-600 hover:bg-blue-700 text-white font-medium py-2 px-3.5 rounded-xl text-xs transition shadow-sm flex items-center gap-1.5">
                ➕ Add Account Mapping
            </button>

            <!-- Sync Button -->
            <form method="POST" action="" onsubmit="return confirm('Do you want to sync all missing account numbers, pull latest full names, and update mobile numbers from debit memos?');">
                <input type="hidden" name="action" value="sync_accounts">
                <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white font-medium py-2 px-3.5 rounded-xl text-xs transition shadow-sm flex items-center gap-1.5">
                    🔄 Sync Accounts
                </button>
            </form>

            <!-- Fix Spelling Button -->
            <form method="POST" action="" onsubmit="return confirm('Merge the same Company / Group / Department / Account Type that are written in different letter case or spacing into ONE spelling (the most used one)?');">
                <input type="hidden" name="action" value="normalize_values">
                <button type="submit" class="bg-teal-600 hover:bg-teal-700 text-white font-medium py-2 px-3.5 rounded-xl text-xs transition shadow-sm flex items-center gap-1.5" title="Merge same values written in different upper / lower case">
                    ✨ Fix Spelling
                </button>
            </form>

            <!-- Bulk Assign Button -->
            <button type="button" onclick="openBulkModal()" class="bg-purple-600 hover:bg-purple-700 text-white font-medium py-2 px-3.5 rounded-xl text-xs transition shadow-sm flex items-center gap-1.5">
                🧩 Bulk Assign
            </button>

            <!-- Export CSV Button -->
            <a href="?action=export_csv" class="bg-emerald-600 hover:bg-emerald-700 text-white font-medium py-2 px-3.5 rounded-xl text-xs transition shadow-sm flex items-center gap-1.5">
                📥 Export CSV
            </a>

            <!-- Trigger Import Modal Button -->
            <button type="button" onclick="openImportModal()" class="bg-slate-700 hover:bg-slate-800 text-white font-medium py-2 px-3.5 rounded-xl text-xs transition shadow-sm flex items-center gap-1.5">
                📁 Import via CSV
            </button>
        </div>
    </div>

    <?php if (!empty($error_message)): ?>
        <div class="mb-4 p-4 bg-red-50 border border-red-200 text-red-700 rounded-xl text-sm">
            <?php echo htmlspecialchars($error_message); ?>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['success'])): ?>
        <div class="mb-4 p-4 bg-green-50 border border-green-200 text-green-700 rounded-xl text-sm">
            Account mapping saved successfully!
        </div>
    <?php elseif (isset($_GET['updated'])): ?>
        <div class="mb-4 p-4 bg-blue-50 border border-blue-200 text-blue-700 rounded-xl text-sm">
            Account mapping updated successfully!
        </div>
    <?php elseif (isset($_GET['deleted'])): ?>
        <div class="mb-4 p-4 bg-yellow-50 border border-yellow-200 text-yellow-700 rounded-xl text-sm">
            Account mapping deleted successfully!
        </div>
    <?php elseif (isset($_GET['normalized'])): ?>
        <div class="mb-4 p-4 bg-teal-50 border border-teal-200 text-teal-700 rounded-xl text-sm">
            Spelling fixed: <strong><?php echo intval($_GET['normalized']); ?></strong> value(s) were merged into one spelling.
        </div>
    <?php elseif (isset($_GET['synced'])): ?>
        <div class="mb-4 p-4 bg-blue-50 border border-blue-200 text-blue-700 rounded-xl text-sm">
            Successfully synced <strong><?php echo intval($_GET['synced']); ?></strong> new account(s), updated full names and mobile numbers<?php if (isset($_GET['co'])): ?>, and filled the Company of <strong><?php echo intval($_GET['co']); ?></strong> account(s) from the debit memos<?php endif; ?>!
        </div>
    <?php elseif (isset($_GET['bulk'])): ?>
        <div class="mb-4 p-4 bg-green-50 border border-green-200 text-green-700 rounded-xl text-sm">
            Bulk assign applied to <strong><?php echo intval($_GET['bulk']); ?></strong> account(s)!
        </div>
    <?php elseif (isset($_GET['imported'])): ?>
        <div class="mb-4 p-4 bg-green-50 border border-green-200 text-green-700 rounded-xl text-sm">
            Successfully imported/updated <strong><?php echo intval($_GET['imported']); ?></strong> record(s) from CSV!
            <?php if (isset($_GET['imp_upd'])): ?>
                (<?php echo intval($_GET['imp_upd']); ?> updated, <?php echo intval($_GET['imp_ins']); ?> new, <?php echo intval($_GET['imp_skip']); ?> skipped / unchanged)
            <?php endif; ?>
            <?php if (!empty($_GET['imp_err'])): ?>
                <div class="mt-2 text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg p-2"><strong>Problems found:</strong> <?php echo htmlspecialchars($_GET['imp_err']); ?></div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- SEARCH & PER-PAGE FILTER BAR -->
    <form method="GET" action="" class="flex flex-col sm:flex-row items-center justify-between mb-4 gap-3">
        <?php if (!empty($sort_col)): ?>
            <input type="hidden" name="sort" value="<?php echo htmlspecialchars($sort_col); ?>">
            <input type="hidden" name="dir" value="<?php echo htmlspecialchars($sort_dir); ?>">
        <?php endif; ?>
        
        <div class="flex items-center gap-3 w-full sm:w-auto">
            <!-- Search Input -->
            <div class="relative flex items-center w-full sm:max-w-xs">
                <input type="text" name="search" value="<?php echo htmlspecialchars($search_query); ?>" placeholder="Search account, name, employee ID, email, group, department, BU admin, president..." class="w-full text-xs border border-gray-300 rounded-xl pl-3 pr-8 py-2 bg-white shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
                <button type="submit" class="absolute right-2.5 text-gray-400 hover:text-gray-600 text-xs">🔍</button>
            </div>

            <!-- Per-Page Dropdown Selector -->
            <div class="flex items-center gap-1.5 text-xs text-gray-600 whitespace-nowrap">
                <select name="limit" onchange="this.form.submit()" class="border border-gray-300 rounded-xl px-2.5 py-2 bg-white shadow-sm text-xs focus:outline-none focus:ring-2 focus:ring-blue-500 cursor-pointer">
                    <option value="10" <?php echo ($limit_input == 10) ? 'selected' : ''; ?>>10 per page</option>
                    <option value="25" <?php echo ($limit_input == 25) ? 'selected' : ''; ?>>25 per page</option>
                    <option value="50" <?php echo ($limit_input == 50) ? 'selected' : ''; ?>>50 per page</option>
                    <option value="100" <?php echo ($limit_input == 100) ? 'selected' : ''; ?>>100 per page</option>
                    <option value="all" <?php echo ($limit_input === 'all') ? 'selected' : ''; ?>>All</option>
                </select>
            </div>
            <div class="flex items-center gap-1.5 text-xs text-gray-600 whitespace-nowrap">
                <select name="status" onchange="this.form.submit()" class="border border-gray-300 rounded-xl px-2.5 py-2 bg-white shadow-sm text-xs focus:outline-none focus:ring-2 focus:ring-blue-500 cursor-pointer">
                    <option value="" <?php echo ($status_filter === '') ? 'selected' : ''; ?>>All status</option>
                    <option value="active" <?php echo ($status_filter === 'active') ? 'selected' : ''; ?>>Active</option>
                    <option value="resigned" <?php echo ($status_filter === 'resigned') ? 'selected' : ''; ?>>Resigned</option>
                </select>
            </div>
        </div>

        <div class="text-xs text-gray-500 font-medium">
            Total Records: <strong><?php echo $total_records; ?></strong>
        </div>
    </form>
    
    <!-- SELECTION BAR -->
    <div id="bulkBar" class="hidden mb-3 flex items-center justify-between bg-purple-50 border border-purple-200 rounded-xl px-4 py-2 text-xs text-purple-800">
        <span><strong id="bulkCount">0</strong> account(s) selected</span>
        <span class="flex gap-2">
            <button type="button" onclick="openBulkModal()" class="bg-purple-600 hover:bg-purple-700 text-white font-medium py-1.5 px-3 rounded-lg transition">Assign Account Type / Company / Group / Department</button>
            <button type="button" onclick="clearSelection()" class="bg-white border border-purple-200 text-purple-700 font-medium py-1.5 px-3 rounded-lg hover:bg-purple-100 transition">Clear</button>
        </span>
    </div>

    <!-- DATA TABLE -->
    <div class="overflow-x-auto border border-gray-200 rounded-2xl shadow-sm">
        <table class="min-w-full divide-y divide-gray-200 text-xs">
            <thead class="bg-gray-50 text-gray-600 font-semibold uppercase">
                <tr>
                    <th class="px-4 py-3 text-left"><input type="checkbox" id="checkAllRows" onclick="toggleAllRows(this)" class="cursor-pointer" title="Select all on this page"></th>
                    <th class="px-6 py-3 text-left">
                        <a href="<?php echo getQueryUrl(['sort' => 'id', 'dir' => ($sort_col === 'id' && $sort_dir === 'ASC') ? 'DESC' : 'ASC', 'page' => 1]); ?>" class="flex items-center hover:text-blue-600 transition">
                            ID <?php echo getSortIcon('id', $sort_col, $sort_dir); ?>
                        </a>
                    </th>
                    <th class="px-6 py-3 text-left">
                        <a href="<?php echo getQueryUrl(['sort' => 'account_number', 'dir' => ($sort_col === 'account_number' && $sort_dir === 'ASC') ? 'DESC' : 'ASC', 'page' => 1]); ?>" class="flex items-center hover:text-blue-600 transition">
                            Account Number <?php echo getSortIcon('account_number', $sort_col, $sort_dir); ?>
                        </a>
                    </th>
                    <th class="px-6 py-3 text-left">
                        <a href="<?php echo getQueryUrl(['sort' => 'full_name', 'dir' => ($sort_col === 'full_name' && $sort_dir === 'ASC') ? 'DESC' : 'ASC', 'page' => 1]); ?>" class="flex items-center hover:text-blue-600 transition">
                            Full Name <?php echo getSortIcon('full_name', $sort_col, $sort_dir); ?>
                        </a>
                    </th>
                    <th class="px-6 py-3 text-left">
                        <a href="<?php echo getQueryUrl(['sort' => 'employee_id', 'dir' => ($sort_col === 'employee_id' && $sort_dir === 'ASC') ? 'DESC' : 'ASC', 'page' => 1]); ?>" class="flex items-center hover:text-blue-600 transition">
                            Employee ID <?php echo getSortIcon('employee_id', $sort_col, $sort_dir); ?>
                        </a>
                    </th>
                    <th class="px-6 py-3 text-left">
                        <a href="<?php echo getQueryUrl(['sort' => 'email_address', 'dir' => ($sort_col === 'email_address' && $sort_dir === 'ASC') ? 'DESC' : 'ASC', 'page' => 1]); ?>" class="flex items-center hover:text-blue-600 transition">
                            Email Address <?php echo getSortIcon('email_address', $sort_col, $sort_dir); ?>
                        </a>
                    </th>
                    <?php foreach ([['mobile_number', 'Mobile Number'], ['account_type', 'Account Type'], ['company', 'Company'], ['group_name', 'Group'], ['department', 'Department'], ['employee_status', 'Status']] as $th): ?>
                    <th class="px-6 py-3 text-left">
                        <a href="<?php echo getQueryUrl(['sort' => $th[0], 'dir' => ($sort_col === $th[0] && $sort_dir === 'ASC') ? 'DESC' : 'ASC', 'page' => 1]); ?>" class="flex items-center hover:text-blue-600 transition">
                            <?php echo $th[1]; ?> <?php echo getSortIcon($th[0], $sort_col, $sort_dir); ?>
                        </a>
                    </th>
                    <?php endforeach; ?>
                    <th class="px-6 py-3 text-center">Actions</th>
                </tr>
            </thead>
            <tbody class="bg-white divide-y divide-gray-100 text-gray-700">
                <?php if (!empty($email_records)): ?>
                    <?php foreach ($email_records as $row): ?>
                        <tr class="hover:bg-gray-50/50 transition">
                            <td class="px-4 py-3.5"><input type="checkbox" class="row-check cursor-pointer" value="<?php echo (int)$row['id']; ?>" onclick="updateBulkBar()"></td>
                            <td class="px-6 py-3.5 text-gray-500"><?php echo htmlspecialchars($row['id'] ?? ''); ?></td>
                            <td class="px-6 py-3.5 font-mono font-semibold text-blue-600"><?php echo htmlspecialchars($row['account_number'] ?? ''); ?></td>
                            <td class="px-6 py-3.5 text-gray-800 font-medium"><?php echo htmlspecialchars($row['full_name'] ?? 'N/A'); ?></td>
                            <td class="px-6 py-3.5 text-gray-800 font-mono"><?php echo htmlspecialchars($row['employee_id'] ?? 'N/A'); ?></td>
                            <td class="px-6 py-3.5 text-gray-800 font-medium"><?php echo htmlspecialchars($row['email_address'] ?? 'N/A'); ?></td>
                            <td class="px-6 py-3.5 text-gray-800 font-medium"><?php echo htmlspecialchars($row['mobile_number'] ?? ''); ?></td>
                            <td class="px-6 py-3.5">
                                <?php if (trim($row['account_type'] ?? '') !== ''): ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-indigo-50 text-indigo-700 whitespace-nowrap"><?php echo htmlspecialchars($row['account_type']); ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="px-6 py-3.5 text-gray-800"><?php echo htmlspecialchars($row['company'] ?? ''); ?></td>
                            <td class="px-6 py-3.5 text-gray-800"><?php echo htmlspecialchars($row['group_name'] ?? ''); ?></td>
                            <td class="px-6 py-3.5 text-gray-800"><?php echo htmlspecialchars($row['department'] ?? ''); ?></td>
                            <?php
                            $is_resigned = strtolower($row['employee_status'] ?? 'active') === 'resigned';
                            $rcp = get_email_recipients($row);
                            ?>
                            <td class="px-6 py-3.5 whitespace-nowrap">
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold <?php echo $is_resigned ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700'; ?>"><?php echo $is_resigned ? 'Resigned' : 'Active'; ?></span>
                                <?php if ($is_resigned): ?>
                                    <div class="text-[10px] mt-1 <?php echo empty($rcp['to']) ? 'text-red-600 font-semibold' : 'text-gray-500'; ?>">
                                        emails → <?php echo empty($rcp['to']) ? 'NO RECIPIENT' : htmlspecialchars($rcp['to'][0]); ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3.5 text-center whitespace-nowrap">
                                <button type="button" title="Edit" aria-label="Edit"
                                    onclick="openEditModal(<?php echo htmlspecialchars(json_encode($row), ENT_QUOTES); ?>)"
                                    class="inline-flex items-center justify-center w-8 h-8 rounded-lg text-blue-600 hover:bg-blue-50 hover:text-blue-800 transition">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931zM19.5 14v4.75A2.25 2.25 0 0117.25 21H5.25A2.25 2.25 0 013 18.75V6.75A2.25 2.25 0 015.25 4.5H10"/></svg>
                                </button>
                                <a href="?action=delete&id=<?php echo $row['id']; ?>" title="Delete" aria-label="Delete"
                                    class="inline-flex items-center justify-center w-8 h-8 rounded-lg text-red-600 hover:bg-red-50 hover:text-red-800 transition"
                                    onclick="return confirm('Are you sure you want to delete this record?');">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 01-2.244 2.077H8.084a2.25 2.25 0 01-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 00-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 00-7.5 0"/></svg>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="13" class="px-6 py-10 text-center text-gray-400 italic">No account mapping records found.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- PAGINATION CONTROLS -->
    <?php if ($total_pages > 1): ?>
        <div class="flex flex-col sm:flex-row items-center justify-between mt-5 gap-3">
            <div class="text-xs text-gray-500">
                Showing <strong><?php echo $offset + 1; ?></strong> to <strong><?php echo min($offset + $limit, $total_records); ?></strong> of <strong><?php echo $total_records; ?></strong> entries
            </div>
            <div class="flex items-center space-x-1">
                <!-- First Page -->
                <?php if ($page > 1): ?>
                    <a href="<?php echo getQueryUrl(['page' => 1]); ?>" class="px-3 py-1.5 text-xs bg-white border border-gray-300 rounded-lg text-gray-700 hover:bg-gray-50 transition">First</a>
                <?php endif; ?>

                <!-- Previous Page -->
                <?php if ($page > 1): ?>
                    <a href="<?php echo getQueryUrl(['page' => $page - 1]); ?>" class="px-3 py-1.5 text-xs bg-white border border-gray-300 rounded-lg text-gray-700 hover:bg-gray-50 transition">Prev</a>
                <?php endif; ?>

                <!-- Numbered Pagination links -->
                <?php
                $start_p = max(1, $page - 2);
                $end_p = min($total_pages, $page + 2);
                for ($i = $start_p; $i <= $end_p; $i++):
                ?>
                    <a href="<?php echo getQueryUrl(['page' => $i]); ?>" class="px-3 py-1.5 text-xs border rounded-lg transition font-medium <?php echo ($i === $page) ? 'bg-blue-600 text-white border-blue-600 shadow-sm' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50'; ?>">
                        <?php echo $i; ?>
                    </a>
                <?php endfor; ?>

                <!-- Next Page -->
                <?php if ($page < $total_pages): ?>
                    <a href="<?php echo getQueryUrl(['page' => $page + 1]); ?>" class="px-3 py-1.5 text-xs bg-white border border-gray-300 rounded-lg text-gray-700 hover:bg-gray-50 transition">Next</a>
                <?php endif; ?>

                <!-- Last Page -->
                <?php if ($page < $total_pages): ?>
                    <a href="<?php echo getQueryUrl(['page' => $total_pages]); ?>" class="px-3 py-1.5 text-xs bg-white border border-gray-300 rounded-lg text-gray-700 hover:bg-gray-50 transition">Last</a>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

</div>

<!-- MODAL: ADD NEW MAPPING -->
<div id="addModal" class="fixed inset-0 z-50 hidden bg-black/50 backdrop-blur-sm flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-2xl w-full p-6 shadow-2xl border border-gray-100" style="max-height:90vh;overflow-y:auto;">
        <div class="flex justify-between items-center mb-4">
            <h3 class="text-sm font-bold text-gray-900 uppercase tracking-wider">Add New Account Mapping</h3>
            <button type="button" onclick="closeAddModal()" class="text-gray-400 hover:text-gray-600 text-sm font-bold">✕</button>
        </div>
        <form method="POST" action="">
            <input type="hidden" name="action" value="save_mapping">
            
            <?php render_mapping_fields('add_'); ?>
            
            <div class="flex justify-end gap-2">
                <button type="button" onclick="closeAddModal()" class="bg-gray-100 hover:bg-gray-200 text-gray-700 font-medium py-2 px-4 rounded-xl text-xs transition">Cancel</button>
                <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white font-medium py-2 px-4 rounded-xl text-xs transition shadow-sm">Save Account Mapping</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL: BULK ASSIGN -->
<div id="bulkModal" class="fixed inset-0 z-50 hidden bg-black/50 backdrop-blur-sm flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-2xl w-full p-6 shadow-2xl border border-gray-100" style="max-height:90vh;overflow-y:auto;">
        <div class="flex justify-between items-center mb-4">
            <h3 class="text-sm font-bold text-gray-900 uppercase tracking-wider">Bulk Assign Account Type / Company / Group / Department</h3>
            <button type="button" onclick="closeBulkModal()" class="text-gray-400 hover:text-gray-600 text-sm font-bold">✕</button>
        </div>
        <form method="POST" action="" onsubmit="return confirmBulk();">
            <input type="hidden" name="action" value="bulk_assign">
            <input type="hidden" name="bulk_ids" id="bulk_ids">
            <input type="hidden" name="f_search" value="<?php echo htmlspecialchars($search_query); ?>">
            <input type="hidden" name="f_status" value="<?php echo htmlspecialchars($status_filter); ?>">

            <p class="text-[11px] font-bold text-gray-400 uppercase tracking-wider mb-2">1. Which accounts?</p>
            <div class="space-y-2 mb-4 text-xs text-gray-700">
                <label class="flex items-center gap-2"><input type="radio" name="scope" value="selected" onchange="onScopeChange()"> Selected rows (<strong id="bulkSelCount">0</strong>)</label>
                <label class="flex items-center gap-2">
                    <input type="radio" name="scope" value="filtered" onchange="onScopeChange()">
                    All results of the current search/filter (<strong><?php echo (int)$total_records; ?></strong>)
                    <?php if ($search_query === '' && $status_filter === ''): ?><span class="text-gray-400">— search or filter first</span><?php endif; ?>
                </label>
                <label class="flex items-center gap-2"><input type="radio" name="scope" value="list" onchange="onScopeChange()"> Paste account numbers</label>
                <div id="bulkListBox" class="hidden">
                    <textarea name="account_list" rows="4" placeholder="One per line, or separated by comma / space" class="w-full px-3 py-2 bg-white border border-gray-300 rounded-xl text-xs font-mono focus:outline-none focus:ring-2 focus:ring-purple-500"></textarea>
                </div>
            </div>

            <p class="text-[11px] font-bold text-gray-400 uppercase tracking-wider mb-2">2. What to set? <span class="normal-case font-normal">(blank fields are left unchanged)</span></p>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-4">
                <div class="sm:col-span-2"><label class="block text-xs font-semibold text-gray-600 mb-1">Account Type</label>
                    <?php echo org_field_select('account_type', 'bulk_account_type', $org_opts['account_type'], '-- No change --'); ?></div>
                <div class="sm:col-span-2"><label class="block text-xs font-semibold text-gray-600 mb-1">Company</label>
                    <?php echo org_field_select('company', 'bulk_company', $org_opts['company'], '-- No change --'); ?></div>
                <div><label class="block text-xs font-semibold text-gray-600 mb-1">Group</label>
                    <?php echo org_field_select('group_name', 'bulk_group_name', $org_opts['group_name'], '-- No change --'); ?></div>
                <div><label class="block text-xs font-semibold text-gray-600 mb-1">Department</label>
                    <?php echo org_field_select('department', 'bulk_department', $org_opts['department'], '-- No change --'); ?></div>
                <div><label class="block text-xs font-semibold text-gray-600 mb-1">Employee Status</label>
                    <select name="employee_status" class="w-full px-3 py-2 bg-white border border-gray-300 rounded-xl text-xs focus:outline-none focus:ring-2 focus:ring-purple-500">
                        <option value="">— no change —</option><option value="active">Active</option><option value="resigned">Resigned</option>
                    </select></div>
                <div><label class="block text-xs font-semibold text-gray-600 mb-1">Other Personnel (CC) <span class="font-normal text-gray-400">replaces existing</span></label>
                    <input type="text" name="other_cc" placeholder="comma or ; separated emails" class="w-full px-3 py-2 bg-white border border-gray-300 rounded-xl text-xs focus:outline-none focus:ring-2 focus:ring-purple-500"></div>
            </div>

            <div class="flex justify-end gap-2">
                <button type="button" onclick="closeBulkModal()" class="bg-gray-100 hover:bg-gray-200 text-gray-700 font-medium py-2 px-4 rounded-xl text-xs transition">Cancel</button>
                <button type="submit" class="bg-purple-600 hover:bg-purple-700 text-white font-medium py-2 px-4 rounded-xl text-xs transition shadow-sm">Apply to Accounts</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL: IMPORT CSV -->
<div id="importModal" class="fixed inset-0 z-50 hidden bg-black/50 backdrop-blur-sm flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl border border-gray-100">
        <div class="flex justify-between items-center mb-4">
            <h3 class="text-sm font-bold text-gray-900 uppercase tracking-wider">Import Account Mapping via CSV</h3>
            <button type="button" onclick="closeImportModal()" class="text-gray-400 hover:text-gray-600 text-sm font-bold">✕</button>
        </div>
        
        <div class="mb-4 flex items-center justify-between bg-blue-50 border border-blue-100 p-3 rounded-xl">
            <div>
                <p class="text-[11px] font-semibold text-blue-800">Need a format guide?</p>
                <p class="text-[10px] text-blue-600">Download the template to start correctly.</p>
            </div>
            <a href="?action=download_template" class="bg-blue-600 hover:bg-blue-700 text-white font-medium py-1.5 px-3 rounded-lg text-[11px] transition shadow-sm flex items-center gap-1">
                📥 Download Template
            </a>
        </div>

        <p class="text-xs text-gray-500 mb-2">Format required: <code class="bg-gray-100 px-1 py-0.5 rounded text-gray-700 break-words"><?php echo implode(', ', $csv_headers); ?></code><br><span class="text-[10px]">Columns are matched by header name (these names or the database names); <code>employee_status</code> = active / resigned. Blank cells keep the existing value.</span></p>
        
        <form method="POST" action="" enctype="multipart/form-data">
            <input type="hidden" name="action" value="upload_csv">
            <div class="mb-4">
                <input type="file" name="csv_file" accept=".csv" required class="w-full text-xs text-gray-600 file:mr-2 file:py-2 file:px-4 file:rounded-xl file:border-0 file:text-xs file:font-semibold file:bg-slate-700 file:text-white hover:file:bg-slate-800 cursor-pointer border border-gray-200 rounded-xl p-2 bg-gray-50">
            </div>
            <div class="flex justify-end gap-2">
                <button type="button" onclick="closeImportModal()" class="bg-gray-100 hover:bg-gray-200 text-gray-700 font-medium py-2 px-4 rounded-xl text-xs transition">Cancel</button>
                <button type="submit" class="bg-slate-700 hover:bg-slate-800 text-white font-medium py-2 px-4 rounded-xl text-xs transition shadow-sm">Upload & Import</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL: EDIT MAPPING -->
<div id="editModal" class="fixed inset-0 z-50 hidden bg-black/50 backdrop-blur-sm flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-2xl w-full p-6 shadow-2xl border border-gray-100" style="max-height:90vh;overflow-y:auto;">
        <div class="flex justify-between items-center mb-4">
            <h3 id="editModalTitle" class="text-sm font-bold text-gray-900 uppercase tracking-wider">Edit Account Mapping</h3>
            <button type="button" onclick="closeEditModal()" class="text-gray-400 hover:text-gray-600 text-sm font-bold">✕</button>
        </div>
        <form method="POST" action="">
            <input type="hidden" name="action" value="save_mapping">
            <input type="hidden" name="record_id" id="edit_record_id">
            
            <?php render_mapping_fields('edit_'); ?>
            
            <div class="flex justify-end gap-2">
                <button type="button" onclick="closeEditModal()" class="bg-gray-100 hover:bg-gray-200 text-gray-700 font-medium py-2 px-4 rounded-xl text-xs transition">Cancel</button>
                <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white font-medium py-2 px-4 rounded-xl text-xs transition shadow-sm">Update Account Mapping</button>
            </div>
        </form>
    </div>
</div>

<!-- JAVASCRIPT FUNCTIONS FOR MODALS -->
<script>
// ---- dropdown + "Add new" fields (Account Type / Company / Group / Department) ----
function orgSelChange(sel) {
    var w = sel.closest('.orgfield'), h = w.querySelector('input[type=hidden]'), n = w.querySelector('.orgnew');
    if (sel.value === '__new__') { n.classList.remove('hidden'); n.focus(); h.value = n.value.trim(); }
    else { n.classList.add('hidden'); n.value = ''; h.value = sel.value; }
}
function orgNewInput(n) { n.closest('.orgfield').querySelector('input[type=hidden]').value = n.value.trim(); }
function orgKey(v) { return String(v).toLowerCase().replace(/\s+/g, ' ').trim(); }
function orgSyncField(w) {
    var h = w.querySelector('input[type=hidden]'), sel = w.querySelector('select'), n = w.querySelector('.orgnew');
    var v = (h.value || '').trim();
    if (v === '') { sel.value = ''; n.classList.add('hidden'); n.value = ''; return; }
    var found = null;
    for (var i = 0; i < sel.options.length; i++) {
        var o = sel.options[i].value;
        if (o !== '' && o !== '__new__' && orgKey(o) === orgKey(v)) { found = o; break; }
    }
    if (found !== null) { sel.value = found; h.value = found; n.classList.add('hidden'); n.value = ''; }
    else { sel.value = '__new__'; n.classList.remove('hidden'); n.value = v; }
}
function orgSyncAll(prefix) {
    document.querySelectorAll('.orgfield[data-id^="' + prefix + '"]').forEach(orgSyncField);
}

function openAddModal() {
    orgSyncAll('add_');
    document.getElementById('addModal').classList.remove('hidden');
}
function closeAddModal() {
    document.getElementById('addModal').classList.add('hidden');
}

function openImportModal() {
    document.getElementById('importModal').classList.remove('hidden');
}
function closeImportModal() {
    document.getElementById('importModal').classList.add('hidden');
}

function getCheckedIds() {
    return Array.prototype.map.call(document.querySelectorAll('.row-check:checked'), function (c) { return c.value; });
}
function updateBulkBar() {
    var n = getCheckedIds().length;
    document.getElementById('bulkCount').innerText = n;
    document.getElementById('bulkBar').classList.toggle('hidden', n === 0);
}
function toggleAllRows(master) {
    document.querySelectorAll('.row-check').forEach(function (c) { c.checked = master.checked; });
    updateBulkBar();
}
function clearSelection() {
    document.querySelectorAll('.row-check').forEach(function (c) { c.checked = false; });
    document.getElementById('checkAllRows').checked = false;
    updateBulkBar();
}
function onScopeChange() {
    var checked = document.querySelector('input[name="scope"]:checked');
    document.getElementById('bulkListBox').classList.toggle('hidden', !checked || checked.value !== 'list');
}
function openBulkModal() {
    var ids = getCheckedIds();
    document.getElementById('bulk_ids').value = ids.join(',');
    document.getElementById('bulkSelCount').innerText = ids.length;
    var radios = document.querySelectorAll('input[name="scope"]');
    radios.forEach(function (r) { r.checked = false; });
    var pick = ids.length > 0 ? 'selected' : '<?php echo ($search_query !== '' || $status_filter !== '') ? 'filtered' : 'list'; ?>';
    document.querySelector('input[name="scope"][value="' + pick + '"]').checked = true;
    onScopeChange();
    orgSyncAll('bulk_');
    document.getElementById('bulkModal').classList.remove('hidden');
}
function closeBulkModal() {
    document.getElementById('bulkModal').classList.add('hidden');
}
function confirmBulk() {
    var scope = document.querySelector('input[name="scope"]:checked');
    if (!scope) { alert('Choose which accounts to update.'); return false; }
    var label = scope.value === 'selected' ? getCheckedIds().length + ' selected account(s)'
              : scope.value === 'filtered' ? 'ALL accounts in the current search/filter (<?php echo (int)$total_records; ?>)'
              : 'the pasted account numbers';
    return confirm('Apply these changes to ' + label + '?');
}

const MAPPING_FIELDS = ['account_number', 'full_name', 'employee_id', 'email_address', 'mobile_number', 'account_type', 'employee_status', 'company', 'group_name', 'department', 'other_cc'];
function openEditModal(row) {
    document.getElementById('edit_record_id').value = row.id;
    MAPPING_FIELDS.forEach(function (f) {
        var v = (row[f] === null || row[f] === undefined || row[f] === 'N/A') ? '' : row[f];
        if (f === 'employee_status' && v === '') { v = 'active'; }
        document.getElementById('edit_' + f).value = v;
    });
    orgSyncAll('edit_');
    document.getElementById('editModalTitle').innerText = 'Edit Account Mapping (ID: ' + row.id + ')';
    document.getElementById('editModal').classList.remove('hidden');
}
function closeEditModal() {
    document.getElementById('editModal').classList.add('hidden');
}
</script>

<?php else: ?>
<?php
$org_view = $db_connection ? org_load_view($db_connection) : ['companies' => [], 'presidents' => [], 'admins' => [], 'no_company' => 0];
if ($tab === 'companies') {
    org_render_companies($org_view, trim($_GET['q'] ?? ''), $error_message ?? '');
} else {
    org_render_units($org_view, trim($_GET['q'] ?? ''), org_norm($_GET['company'] ?? ''), !empty($_GET['unset']), $error_message ?? '');
}
org_render_modal($tab);
?>
<?php endif; ?>

<?php
$content = ob_get_clean();
if (function_exists('render_layout')) {
    render_layout("Account Mapping", $content);
} else {
    echo $content;
}
?>