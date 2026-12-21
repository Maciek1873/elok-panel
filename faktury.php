<?php
// ELOK – faktury z umów przez wFirma: proforma na zaliczkę, potem faktura zaliczkowa.
// Panel tylko przygotowuje dokument. Nic nie powstaje w wFirma ani nie idzie do klienta bez kliknięcia „Zatwierdź”.
// Wymaga umowy.php (um_dir, um_http, um_mail, um_nip_lookup).
if (!defined('ELOK')) { http_response_code(403); exit; }

define('FV_SCHEMA', '2');
$GLOBALS['FV_RODZAJ'] = array('proforma' => 'Proforma na zaliczkę', 'zaliczkowa' => 'Faktura zaliczkowa');
$GLOBALS['FV_STATUS'] = array('do_zatwierdzenia' => 'Do zatwierdzenia', 'w_toku' => 'Wystawiam…', 'wystawiona' => 'Wystawiona', 'wyslana' => 'Wysłana do klienta', 'pominieta' => 'Pominięta');

function fv_migrate_if() {
    if (setting('fv_schema') === FV_SCHEMA) return;
    db()->exec("CREATE TABLE IF NOT EXISTS um_faktury (
        id INT AUTO_INCREMENT PRIMARY KEY, umowa_id INT NOT NULL, rodzaj VARCHAR(20) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'do_zatwierdzenia',
        nazwa VARCHAR(255) NOT NULL DEFAULT '', netto DECIMAL(12,2) NOT NULL DEFAULT 0, vat VARCHAR(5) NOT NULL DEFAULT '23', brutto DECIMAL(12,2) NOT NULL DEFAULT 0,
        termin_dni INT NOT NULL DEFAULT 7, proforma_id INT NULL, wf_id BIGINT NULL, numer VARCHAR(80) NOT NULL DEFAULT '', pdf_plik VARCHAR(255) NOT NULL DEFAULT '',
        email VARCHAR(190) NOT NULL DEFAULT '', blad VARCHAR(500) NOT NULL DEFAULT '',
        wystawiona_at DATETIME NULL, wyslana_at DATETIME NULL, zaplacona_at DATETIME NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
        KEY um (umowa_id), KEY st (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // v2: klucz unikalny – jedna proforma na umowę i jedna zaliczkowa na proformę (bez dubli przy równoczesnych zapytaniach)
    add_col('um_faktury', 'klucz', 'VARCHAR(40) NULL');
    if (!val("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='um_faktury' AND INDEX_NAME='kl'")) {
        $seen = array();
        foreach (all("SELECT id, rodzaj, umowa_id, proforma_id, status, wf_id FROM um_faktury ORDER BY (wf_id IS NULL), (status='pominieta'), id") as $r) {
            $k = $r['rodzaj'] === 'proforma' ? 'P-' . $r['umowa_id'] : 'Z-' . (int)$r['proforma_id'];
            if (!isset($seen[$k])) { $seen[$k] = 1; q('UPDATE um_faktury SET klucz=? WHERE id=?', array($k, $r['id'])); }
            elseif ($r['status'] === 'do_zatwierdzenia' && !$r['wf_id']) q("UPDATE um_faktury SET status='pominieta', blad='Duplikat – usunięty automatycznie' WHERE id=?", array($r['id']));
        }
        db()->exec('ALTER TABLE um_faktury ADD UNIQUE KEY kl (klucz)');
    }
    $def = array('um_wf_access' => '', 'um_wf_secret' => '', 'um_wf_app' => '', 'um_wf_company' => '', 'um_wf_konto' => '', 'um_wf_logo' => '1', 'um_wf_typ_zal' => 'advance');
    foreach ($def as $k => $v) if (setting($k, null) === null) setting_set($k, $v);
    setting_set('fv_schema', FV_SCHEMA);
}

// ---------- wFirma API (api2.wfirma.pl, JSON, klucze API) ----------
function fv_ready() { return setting('um_wf_access') !== '' && setting('um_wf_secret') !== '' && setting('um_wf_app') !== ''; }
function fv_call($module, $action, $body = null, $raw = false) {
    if (!fv_ready()) throw new Exception('wFirma nie jest podłączona – wpisz klucze w Umowy → Ustawienia → wFirma.');
    $q = array('inputFormat' => 'json', 'outputFormat' => 'json');
    if (setting('um_wf_company') !== '') $q['company_id'] = setting('um_wf_company');
    $h = array('accessKey: ' . setting('um_wf_access'), 'secretKey: ' . setting('um_wf_secret'), 'appKey: ' . setting('um_wf_app'), 'Content-Type: application/json', 'Accept: application/json');
    $json = $body === null ? null : json_encode($body, JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    list($code, $j, $txt) = um_http($body === null ? 'GET' : 'POST', 'https://api2.wfirma.pl/' . $module . '/' . $action . '?' . http_build_query($q), $json, $h);
    if ($raw && substr((string)$txt, 0, 4) === '%PDF') return $txt;
    if (!is_array($j)) throw new Exception('wFirma: nieoczekiwana odpowiedź (HTTP ' . $code . ').');
    $st = isset($j['status']['code']) ? $j['status']['code'] : '';
    if ($st !== 'OK') {
        $msgs = array(); $fields = array();
        array_walk_recursive($j, function ($v, $k) use (&$msgs, &$fields) { if (!is_string($v) || $v === '') return; if ($k === 'message' || $k === 'error') $msgs[] = $v; elseif ($k === 'field') $fields[] = $v; });
        if ($fields) $msgs[] = 'pole: ' . implode(', ', array_unique($fields));
        error_log('ELOK wFirma ' . $module . '/' . $action . ' → ' . $st . ' ' . mb_substr((string)$txt, 0, 1500));
        $nice = array('AUTH' => 'złe klucze API', 'ACCESS DENIED' => 'brak uprawnień (sprawdź klucze)', 'COMPANY ID REQUIRED' => 'konto ma kilka firm – wpisz ID firmy w ustawieniach',
            'NOT FOUND' => 'nie znaleziono', 'ACTION NOT FOUND' => 'ta funkcja nie jest dostępna w API', 'TOTAL REQUESTS LIMIT EXCEEDED' => 'przekroczony limit API');
        throw new Exception('wFirma: ' . (isset($nice[$st]) ? $nice[$st] : $st) . ($msgs ? ' – ' . implode('; ', array_unique($msgs)) : '') . ' [' . $module . '/' . preg_replace('/\/\d+$/', '', $action) . ']');
    }
    return $j;
}
function fv_first($j, $container, $obj) {
    $c = isset($j[$container]) ? $j[$container] : array();
    if (isset($c[$obj])) return $c[$obj];
    foreach ((array)$c as $v) if (is_array($v) && isset($v[$obj])) return $v[$obj];
    return null;
}
function fv_wrap($container, $obj, $data) { return array($container => array('0' => array($obj => $data))); }
function fv_find($module, $obj, $field, $value) {
    $j = fv_call($module, 'find', array($module => array('parameters' => array('conditions' => array('0' => array('condition' => array('field' => $field, 'operator' => 'eq', 'value' => $value))), 'limit' => 5))));
    return fv_first($j, $module, $obj);
}

// ---------- Kontrahent: po NIP z wFirma, inaczej dodajemy z danych klienta (adres z umowy albo z Białej listy VAT) ----------
function fv_kontrahent($k) {
    $nip = preg_replace('/\D/', '', (string)$k['nip']);
    if ($nip !== '') {
        $f = fv_find('contractors', 'contractor', 'nip', $nip);
        if (!empty($f['id'])) return array('id' => (int)$f['id']);
    }
    $c = array('name' => trim((string)$k['nazwa']), 'country' => 'PL', 'email' => trim((string)$k['email']), 'phone' => trim((string)$k['telefon']));
    if ($nip !== '') { $c['nip'] = $nip; $c['tax_id_type'] = 'nip'; } else $c['tax_id_type'] = 'none';
    if (preg_match('/^(.*?),?\s*(\d{2}-\d{3})\s+(.+)$/u', trim((string)$k['adres']), $m)) { $c['street'] = trim($m[1], ' ,'); $c['zip'] = $m[2]; $c['city'] = trim($m[3], ' ,'); }
    elseif ($nip !== '') {
        $g = um_nip_lookup($nip);
        if (preg_match('/^(.*?),?\s*(\d{2}-\d{3})\s+(.+)$/u', (string)$g['adres'], $m)) { $c['street'] = trim($m[1], ' ,'); $c['zip'] = $m[2]; $c['city'] = trim($m[3], ' ,'); }
        if ($c['name'] === '') $c['name'] = $g['nazwa'];
    }
    if (empty($c['street'])) throw new Exception('Brak adresu klienta (ulica, kod, miasto). Uzupełnij adres w karcie klienta w formacie „ul. Przykładowa 1, 00-000 Miasto”.');
    $c = array_filter($c, function ($v) { return $v !== '' && $v !== null; });
    $j = fv_call('contractors', 'add', fv_wrap('contractors', 'contractor', $c));
    $d = fv_first($j, 'contractors', 'contractor');
    if (empty($d['id'])) throw new Exception('wFirma nie zwróciła ID nowego kontrahenta.');
    return array('id' => (int)$d['id']);
}

// ---------- Plan faktur z umowy ----------
function fv_plan($u) {
    $p = um_pola($u);
    $kwota = isset($p['kwota']) ? um_num($p['kwota']) : 0;
    $proc = isset($p['zaliczka_proc']) ? um_num($p['zaliczka_proc']) : 0;
    $dni = isset($p['platnosc_dni']) ? (int)um_num($p['platnosc_dni']) : 7;
    if ($kwota <= 0 || $proc <= 0) return null;
    $netto = round($kwota * $proc / 100, 2);
    return array('netto' => $netto, 'brutto' => round($netto * 1.23, 2), 'proc' => $proc, 'dni' => max(1, $dni ?: 7),
        'nazwa' => 'Zaliczka ' . rtrim(rtrim(number_format($proc, 2, ',', ''), '0'), ',') . '% na wykonanie i wdrożenie oprogramowania – umowa nr ' . $u['numer']);
}
// zawarte umowy wdrożeniowe bez proformy → proforma czeka na zatwierdzenie (wołane z crona i przy otwarciu listy)
function fv_sync() {
    fv_migrate_if();
    $n = 0;
    foreach (all("SELECT u.* FROM um_umowy u LEFT JOIN um_faktury f ON f.umowa_id=u.id AND f.rodzaj='proforma' WHERE u.status='zawarta' AND u.typ='wdrozenie' AND f.id IS NULL") as $u) {
        $pl = fv_plan($u); if (!$pl) continue;
        $k = um_klient($u['klient_id']);
        $ins = q('INSERT IGNORE INTO um_faktury(umowa_id,rodzaj,status,nazwa,netto,vat,brutto,termin_dni,email,klucz,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
            array($u['id'], 'proforma', 'do_zatwierdzenia', $pl['nazwa'], $pl['netto'], '23', $pl['brutto'], $pl['dni'], $k ? $k['email'] : '', 'P-' . $u['id'], now(), now()));
        if ($ins->rowCount() !== 1) continue;   // inne zapytanie właśnie ją dodało
        um_log($u['id'], 'fv_przygotowana', 'Proforma na zaliczkę ' . um_kwota($pl['brutto']) . ' zł brutto czeka na zatwierdzenie');
        $n++;
        push('Proforma do zatwierdzenia', $u['numer'] . ' – ' . ($k ? $k['nazwa'] : '') . ': ' . um_kwota($pl['brutto']) . ' zł brutto', BASE_URL . '/#umowy');
    }
    return $n;
}
function fv_row($id) { return one('SELECT * FROM um_faktury WHERE id=?', array((int)$id)); }
function fv_lista($umowaId = 0) {
    $w = ($umowaId ? 'f.umowa_id=' . (int)$umowaId : "f.status<>'pominieta'") . ' AND (f.klucz IS NOT NULL OR f.wf_id IS NOT NULL)';   // bez dawnych dubli
    return all('SELECT f.*, u.numer umowa_numer, k.nazwa klient FROM um_faktury f JOIN um_umowy u ON u.id=f.umowa_id LEFT JOIN um_klienci k ON k.id=u.klient_id WHERE ' . $w . ' ORDER BY f.id DESC LIMIT 200');
}

// ---------- Wystawienie w wFirma (po kliknięciu „Zatwierdź”) ----------
function fv_wystaw($id, $wyslij = true) {
    $f = fv_row($id);
    if (!$f) throw new Exception('Nie ma takiej faktury.');
    if ($f['status'] !== 'do_zatwierdzenia') throw new Exception('Ta faktura jest już wystawiona albo pominięta.');
    $u = um_get_row($f['umowa_id']); $k = um_klient($u['klient_id']);
    if (!$k) throw new Exception('Brak danych klienta.');
    // blokada przed podwójnym kliknięciem
    if (q("UPDATE um_faktury SET status='w_toku', updated_at=? WHERE id=? AND status='do_zatwierdzenia'", array(now(), $f['id']))->rowCount() !== 1) throw new Exception('Faktura jest właśnie wystawiana.');
    try {
        $dzis = date('Y-m-d');
        $inv = array(
            'type' => $f['rodzaj'] === 'proforma' ? 'proforma' : (setting('um_wf_typ_zal') ?: 'advance'),
            'price_type' => 'netto', 'paymentmethod' => 'transfer', 'date' => $dzis, 'disposaldate' => $dzis,
            'paymentdate' => date('Y-m-d', strtotime('+' . max(1, (int)$f['termin_dni']) . ' days')),
            'description' => 'Umowa nr ' . $u['numer'] . '.',
            'id_external' => 'ELOK-' . $f['id'],
            'contractor' => fv_kontrahent($k),
            'invoicecontents' => array('0' => array('invoicecontent' => array('name' => $f['nazwa'], 'unit' => 'usł.', 'count' => 1, 'price' => (float)$f['netto'], 'vat' => (string)$f['vat']))),
        );
        if ($f['rodzaj'] === 'zaliczkowa') {
            $inv['paymentdate'] = $f['zaplacona_at'] ? substr($f['zaplacona_at'], 0, 10) : $dzis;
            $inv['alreadypaid_initial'] = (float)$f['brutto'];
        }
        if ($f['rodzaj'] === 'zaliczkowa' && setting('um_wf_schema_zal') !== '') $inv['schema'] = setting('um_wf_schema_zal');   // schemat podpatrzony z zaliczkowej wystawionej ręcznie w wFirma
        if ((int)setting('um_wf_konto')) $inv['company_account'] = array('id' => (int)setting('um_wf_konto'));
        if ($f['rodzaj'] === 'zaliczkowa' && strpos((string)setting('um_wf_wzor_zal'), '"v":4') === false) { $st = json_decode((string)setting('um_wf_wzor_zal'), true); fv_ucz_zaliczkowa(!empty($st['numer']) ? $st['numer'] : ''); }   // ustawienia z ręcznej zaliczkowej w wFirma
        $warianty = array($inv);
        if ($f['rodzaj'] === 'zaliczkowa') {
            $wz = json_decode((string)setting('um_wf_wzor_zal'), true); if (!is_array($wz)) $wz = array();
            foreach (array('type', 'schema', 'series') as $kk) if (!empty($wz[$kk])) $inv[$kk] = $wz[$kk];
            $pf = $f['proforma_id'] ? fv_row($f['proforma_id']) : null;
            $link = !empty($wz['link']) ? $wz['link'] : 'order';   // pole, którym ręczna zaliczkowa wskazuje proformę
            if ($pf && $pf['wf_id']) $inv[$link] = array('id' => (int)$pf['wf_id']);
            // jak w ręcznej zaliczkowej: dekretacja nie automatyczna (ledger_auto 0, księgowa dekretuje w wFirma)
            $inv['ledger_auto'] = 0;
            if (!empty($wz['account_type'])) $inv['account_type'] = $wz['account_type'];
            $warianty = array($inv);   // kolejne próby: ze schematem księgowym, bez serii
            if (!empty($wz['ledger_operation_schema'])) { $v = $inv; $v['ledger_operation_schema'] = $wz['ledger_operation_schema']; $warianty[] = $v; }
            if (!empty($inv['series'])) { $v = $inv; unset($v['series']); $warianty[] = $v; }
        }
        $bl = array();
        foreach ($warianty as $i => $v) {
            try { $j = fv_call('invoices', 'add', fv_wrap('invoices', 'invoice', $v)); break; }
            catch (Exception $e) { $bl[] = $e->getMessage(); if ($i === count($warianty) - 1 || !preg_match('/nie znaleziono|niepoprawne|dekretacj|schemat/i', $e->getMessage())) throw new Exception(count($bl) > 1 ? implode(' | ', array_unique($bl)) : $e->getMessage()); }
        }
        $d = fv_first($j, 'invoices', 'invoice');
        if (empty($d['id'])) throw new Exception('wFirma nie zwróciła numeru dokumentu.');
        $numer = (string)(isset($d['fullnumber']) && $d['fullnumber'] !== '' ? $d['fullnumber'] : (isset($d['number']) ? $d['number'] : ''));
        q("UPDATE um_faktury SET status='wystawiona', wf_id=?, numer=?, blad='', wystawiona_at=?, updated_at=? WHERE id=?", array((int)$d['id'], $numer, now(), now(), $f['id']));
        um_log($u['id'], 'fv_wystawiona', ($f['rodzaj'] === 'proforma' ? 'Proforma ' : 'Faktura zaliczkowa ') . $numer . ' wystawiona w wFirma');
    } catch (Exception $e) {
        $m = $e->getMessage();
        if ($f['rodzaj'] === 'zaliczkowa') { $wz = json_decode((string)setting('um_wf_wzor_zal'), true); if (!empty($wz['numer'])) $m .= ' (wzór: ' . $wz['numer'] . ', typ ' . (isset($wz['type']) ? $wz['type'] : '?') . (isset($wz['refs']) ? ', powiązania: ' . ($wz['refs'] !== '' ? $wz['refs'] : 'brak') : '') . (!empty($wz['link']) ? ', proforma przez ' . $wz['link'] : '') . (!empty($wz['ledger_operation_schema']['id']) ? ', schemat ' . $wz['ledger_operation_schema']['id'] : '') . ')'; }
        q("UPDATE um_faktury SET status='do_zatwierdzenia', blad=?, updated_at=? WHERE id=?", array(mb_substr($m, 0, 500), now(), $f['id']));
        throw new Exception($m);
    }
    try { fv_pdf_zapisz($f['id']); } catch (Exception $e) { q('UPDATE um_faktury SET blad=? WHERE id=?', array(mb_substr('PDF: ' . $e->getMessage(), 0, 500), $f['id'])); }
    if ($wyslij) fv_wyslij($f['id']);
    return fv_row($f['id']);
}
function fv_pdf_zapisz($id) {
    $f = fv_row($id);
    $body = array('invoices' => array('parameters' => array('0' => array('parameter' => array('name' => 'page', 'value' => 'invoice')), '1' => array('parameter' => array('name' => 'address', 'value' => 0)),
        '2' => array('parameter' => array('name' => 'leaflet', 'value' => 0)), '3' => array('parameter' => array('name' => 'duplicate', 'value' => 0)))));
    $pdf = fv_call('invoices', 'download/' . (int)$f['wf_id'], $body, true);
    if (!is_string($pdf) || substr($pdf, 0, 4) !== '%PDF') throw new Exception('wFirma nie zwróciła pliku PDF.');
    $pdf = fv_relogo($pdf);
    $rel = 'faktury/' . (int)$f['umowa_id'] . '/' . preg_replace('/[^A-Za-z0-9_-]+/', '_', ($f['rodzaj'] === 'proforma' ? 'Proforma_' : 'Faktura_zaliczkowa_') . $f['numer']) . '.pdf';
    um_dir(dirname($rel));
    if (file_put_contents(um_dir() . '/' . $rel, $pdf) === false) throw new Exception('Nie udało się zapisać PDF na serwerze.');
    q('UPDATE um_faktury SET pdf_plik=? WHERE id=?', array($rel, $f['id']));
    return $rel;
}
// domyślna wiadomość do klienta (zwykły tekst, do poprawienia przed wysłaniem)
function fv_mail_domyslny($f) {
    $u = um_get_row($f['umowa_id']);
    $kw = um_kwota($f['brutto']) . ' zł brutto';
    $podpis = "Pozdrawiam\n" . trim(setting('um_f_r_imie') . ' ' . setting('um_f_r_nazwisko')) . "\nELOK";
    if ($f['rodzaj'] === 'proforma') {
        $termin = date('d.m.Y', strtotime(substr((string)$f['wystawiona_at'], 0, 10) . ' +' . (int)$f['termin_dni'] . ' days'));
        return array('Proforma ' . $f['numer'] . ' – zaliczka do umowy ' . $u['numer'],
            "Dzień dobry,\n\nw załączniku przesyłam fakturę proforma " . $f['numer'] . ' na zaliczkę do umowy nr ' . $u['numer'] . ' – ' . $kw . ".\n\n"
            . 'Termin płatności: ' . $termin . ". Numer konta jest na proformie, w tytule przelewu proszę wpisać numer proformy.\n\n"
            . "Po zaksięgowaniu wpłaty wystawię fakturę zaliczkową i zaczynamy prace.\n\n" . $podpis);
    }
    return array('Faktura zaliczkowa ' . $f['numer'] . ' – umowa ' . $u['numer'],
        "Dzień dobry,\n\ndziękuję za wpłatę zaliczki. W załączniku faktura zaliczkowa " . $f['numer'] . ' na ' . $kw . ' do umowy nr ' . $u['numer'] . ".\n\nFaktura jest opłacona.\n\n" . $podpis);
}
function fv_wyslij($id, $to = '', $temat = '', $tresc = '') {
    $f = fv_row($id);
    if (!in_array($f['status'], array('wystawiona', 'wyslana'), true)) throw new Exception('Najpierw wystaw dokument w wFirma.');
    fv_pdf_zapisz($f['id']);   // zawsze świeży PDF z wFirma (z aktualnym logo)
    $f = fv_row($id);
    list($dt, $dtr) = fv_mail_domyslny($f);
    $to = trim($to) !== '' ? trim($to) : $f['email'];
    $temat = trim($temat) !== '' ? trim($temat) : $dt;
    $tresc = trim($tresc) !== '' ? trim($tresc) : $dtr;
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new Exception('Błędny e-mail klienta.');
    $p = array();
    foreach (preg_split('/\n\s*\n/', str_replace("\r", '', $tresc)) as $par) if (trim($par) !== '') $p[] = nl2br(h(trim($par)), false);
    $plik = basename($f['pdf_plik']);
    $txt = $tresc . "\n";
    if (!um_mail($to, $temat, um_mail_html($temat, $p), $txt, array(array($plik, file_get_contents(um_dir() . '/' . $f['pdf_plik']), 'application/pdf'))))
        throw new Exception('Serwer nie przyjął maila. Dokument jest w wFirma, spróbuj wysłać jeszcze raz.');
    q("UPDATE um_faktury SET status='wyslana', email=?, wyslana_at=?, blad='', updated_at=? WHERE id=?", array($to, now(), now(), $f['id']));
    um_log($f['umowa_id'], 'fv_wyslana', $f['numer'] . ' wysłana na ' . $to);
}
// Typ, schemat księgowy i seria faktury zaliczkowej – z ostatniej zaliczkowej wystawionej ręcznie w wFirma.
// wFirma bez schematu odrzuca zaliczkową („Brak zdefiniowanego schematu księgowego”), a ręczne mają go ustawionego.
// dekretacja z ręcznej zaliczkowej: bez ID wpisów, kwoty przeliczone na nową fakturę
function fv_bez_id($a) { $o = array(); foreach ($a as $k => $v) { if ($k === 'id') continue; $o[$k] = is_array($v) ? fv_bez_id($v) : $v; } return $o; }
function fv_skaluj($a, $r) {
    $o = array();
    foreach ($a as $k => $v) {
        if (is_array($v)) $o[$k] = fv_skaluj($v, $r);
        elseif (is_numeric($v) && preg_match('/amount|value|kwota|price|total|netto|brutto|tax/i', (string)$k)) $o[$k] = round((float)$v * $r, 2);
        else $o[$k] = $v;
    }
    return $o;
}
function fv_czy_zal($x) {
    if (!is_array($x)) return false;
    $t = isset($x['type']) ? (string)$x['type'] : '';
    if ($t === 'proforma' || strpos($t, 'receipt') !== false || $t === 'correction') return false;
    if (stripos($t, 'advance') !== false) return true;
    $nr = isset($x['fullnumber']) ? (string)$x['fullnumber'] : '';
    if (preg_match('/^(FZ|FZAL|ZAL|FA\s*ZAL)/i', $nr) || stripos($nr, 'ZAL') !== false) return true;
    $ser = isset($x['series']['name']) ? (string)$x['series']['name'] : '';
    return stripos($ser, 'zalicz') !== false;
}
// pierwsza zaliczkowa z panelu: bierzemy typ, schemat księgowy i serię z zaliczkowej wystawionej ręcznie w wFirma
// $numer – numer konkretnej ręcznej zaliczkowej (gdy sami jej nie znajdziemy)
function fv_ucz_zaliczkowa($numer = '') {
    $typy = array(); $wzor = null; $numer = trim((string)$numer);
    if ($numer !== '') {
        $wzor = fv_find('invoices', 'invoice', 'fullnumber', $numer);
        if (empty($wzor['id'])) throw new Exception('Nie znalazłem w wFirma dokumentu ' . $numer . '. Wpisz numer dokładnie tak, jak jest w wFirma.');
    }
    if (!$wzor) foreach (array('FZ%', 'ZAL%', '%ZAL%', '%zal%') as $wz) {   // szukanie po numerze
        try { $j = fv_call('invoices', 'find', array('invoices' => array('parameters' => array('conditions' => array('0' => array('condition' => array('field' => 'fullnumber', 'operator' => 'like', 'value' => $wz))), 'limit' => 20)))); }
        catch (Exception $e) { continue; }
        foreach ((isset($j['invoices']) ? (array)$j['invoices'] : array()) as $v) { $x = is_array($v) && isset($v['invoice']) ? $v['invoice'] : null; if (fv_czy_zal($x)) { $wzor = $x; break 2; } }
    }
    for ($page = 1; $page <= 15 && !$wzor; $page++) {   // przegląd dokumentów (bez paragonów)
        $par = array('conditions' => array('0' => array('condition' => array('field' => 'type', 'operator' => 'ne', 'value' => 'receipt_fiscal_normal'))), 'order' => array('desc' => 'date'), 'limit' => 100, 'page' => $page);
        try { $j = fv_call('invoices', 'find', array('invoices' => array('parameters' => $par))); }
        catch (Exception $e) { unset($par['conditions']); $j = fv_call('invoices', 'find', array('invoices' => array('parameters' => $par))); }
        $rows = isset($j['invoices']) ? (array)$j['invoices'] : array();
        if (!$rows) break;
        foreach ($rows as $v) {
            $x = is_array($v) && isset($v['invoice']) ? $v['invoice'] : null; if (!$x) continue;
            $typy[isset($x['type']) ? (string)$x['type'] : ''] = 1;
            if (fv_czy_zal($x)) { $wzor = $x; break; }
        }
    }
    if (!$wzor) throw new Exception('ZAL_WZOR: Nie znalazłem sam ręcznej faktury zaliczkowej w wFirma (typy na koncie: ' . implode(', ', array_keys($typy)) . '). Kliknij „Wskaż ręczną zaliczkową” i wpisz numer jednej z nich.');
    if (!empty($wzor['id'])) { try { $full = fv_first(fv_call('invoices', 'get/' . (int)$wzor['id']), 'invoices', 'invoice'); if ($full) $wzor = $full; } catch (Exception $e) {} }
    if (empty($wzor['type']) || $wzor['type'] === 'proforma') throw new Exception('Dokument ' . (isset($wzor['fullnumber']) ? $wzor['fullnumber'] : $numer) . ' to nie faktura zaliczkowa.');
    $o = array('type' => (string)$wzor['type'], 'numer' => isset($wzor['fullnumber']) ? $wzor['fullnumber'] : '');
    if (!empty($wzor['schema'])) $o['schema'] = $wzor['schema'];
    if (!empty($wzor['series']['id'])) $o['series'] = array('id' => (int)$wzor['series']['id']);
    if (!empty($wzor['ledger_operation_schema']['id'])) $o['ledger_operation_schema'] = array('id' => (int)$wzor['ledger_operation_schema']['id']);
    if (!empty($wzor['ledger_operations']) && is_array($wzor['ledger_operations'])) $o['ledger_operations'] = fv_bez_id($wzor['ledger_operations']);
    if (!empty($wzor['total'])) $o['brutto'] = (float)$wzor['total'];
    if (!empty($wzor['account_type'])) $o['account_type'] = (string)$wzor['account_type'];
    foreach (array('order', 'parent') as $kk) {   // które pole wskazuje proformę, z której zrobiono zaliczkową
        if (empty($wzor[$kk]['id'])) continue;
        try { $p = fv_first(fv_call('invoices', 'get/' . (int)$wzor[$kk]['id']), 'invoices', 'invoice'); if (!empty($p['type']) && $p['type'] === 'proforma') { $o['link'] = $kk; break; } } catch (Exception $e) {}
    }
    $refs = array();   // do diagnozy
    foreach ($wzor as $kk => $vv) if (is_array($vv) && !empty($vv['id']) && !in_array($kk, array('contractor', 'contractor_detail', 'contractor_receiver', 'company', 'company_detail', 'translation_language', 'email'), true)) $refs[] = $kk;
    $o['refs'] = implode(',', $refs); $o['v'] = 4;
    setting_set('um_wf_wzor_zal', json_encode($o, JSON_UNESCAPED_UNICODE));
    return $o;
}
// dokument wystawiony ręcznie w wFirma → podpinamy go po numerze (PDF z logo ELOK, wysyłka z panelu)
// przy okazji zapamiętujemy typ i schemat księgowy zaliczkowej, żeby następne szły już same
function fv_podepnij($id, $numer) {
    $f = fv_row($id);
    if (!$f || !in_array($f['status'], array('do_zatwierdzenia'), true)) throw new Exception('Podpiąć można tylko dokument, który czeka na wystawienie.');
    $numer = trim($numer); if ($numer === '') throw new Exception('Wpisz numer dokumentu z wFirma.');
    $d = fv_find('invoices', 'invoice', 'fullnumber', $numer);
    if (empty($d['id'])) throw new Exception('Nie znalazłem w wFirma dokumentu ' . $numer . '. Wpisz numer dokładnie tak, jak jest w wFirma.');
    $d = fv_first(fv_call('invoices', 'get/' . (int)$d['id']), 'invoices', 'invoice') ?: $d;
    if ($f['rodzaj'] === 'zaliczkowa') {
        if (!empty($d['type']) && $d['type'] !== 'proforma') setting_set('um_wf_typ_zal', (string)$d['type']);
        if (!empty($d['schema']) && is_string($d['schema'])) setting_set('um_wf_schema_zal', (string)$d['schema']);
    }
    q("UPDATE um_faktury SET status='wystawiona', wf_id=?, numer=?, blad='', wystawiona_at=?, updated_at=? WHERE id=?", array((int)$d['id'], (string)(!empty($d['fullnumber']) ? $d['fullnumber'] : $numer), now(), now(), $f['id']));
    um_log($f['umowa_id'], 'fv_wystawiona', $numer . ' wystawiona ręcznie w wFirma i podpięta w panelu');
    try { fv_pdf_zapisz($f['id']); } catch (Exception $e) { q('UPDATE um_faktury SET blad=? WHERE id=?', array(mb_substr('PDF: ' . $e->getMessage(), 0, 500), $f['id'])); }
    return array('typ' => isset($d['type']) ? $d['type'] : '', 'schema' => isset($d['schema']) && is_string($d['schema']) ? $d['schema'] : '');
}
// zaliczka wpłynęła → faktura zaliczkowa czeka na zatwierdzenie
function fv_wplata($id, $data = '') {
    $f = fv_row($id);
    if (!$f || $f['rodzaj'] !== 'proforma' || !in_array($f['status'], array('wystawiona', 'wyslana'), true)) throw new Exception('Wpłatę oznaczasz na wystawionej proformie.');
    if (val("SELECT COUNT(*) FROM um_faktury WHERE proforma_id=? AND rodzaj='zaliczkowa'", array($f['id']))) throw new Exception('Faktura zaliczkowa do tej proformy już jest.');
    $d = preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) ? $data : date('Y-m-d');
    q('UPDATE um_faktury SET zaplacona_at=?, updated_at=? WHERE id=?', array($d . ' 12:00:00', now(), $f['id']));
    $ins = q('INSERT IGNORE INTO um_faktury(umowa_id,rodzaj,status,nazwa,netto,vat,brutto,termin_dni,proforma_id,email,klucz,zaplacona_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        array($f['umowa_id'], 'zaliczkowa', 'do_zatwierdzenia', $f['nazwa'], $f['netto'], $f['vat'], $f['brutto'], 0, $f['id'], $f['email'], 'Z-' . $f['id'], $d . ' 12:00:00', now(), now()));
    if ($ins->rowCount() !== 1) throw new Exception('Faktura zaliczkowa do tej proformy już jest.');
    um_log($f['umowa_id'], 'fv_wplata', 'Zaliczka wpłynęła (' . um_data_pl($d) . ') – faktura zaliczkowa czeka na zatwierdzenie');
}

// ---------- Logo ELOK na PDF z wFirma ----------
// W wFirma zostaje logo firmy (jedno na firmę). Podmieniamy obrazek logo w PDF na faktura_logo.png (samo „ELOK.”) – treść dokumentu bez zmian.
// Dopisujemy nową wersję obiektu-obrazka (aktualizacja przyrostowa PDF), szyfrowaną tym samym kluczem. Gdy coś się nie zgadza – oryginał.
function fv_hash2b($pwd, $salt, $udata = '') {
    $k = hash('sha256', $pwd . $salt . $udata, true);
    for ($i = 0; ; $i++) {
        $k1 = str_repeat($pwd . $k . $udata, 64);
        $e = openssl_encrypt($k1, 'aes-128-cbc', substr($k, 0, 16), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, substr($k, 16, 16));
        $sum = 0; for ($j = 0; $j < 16; $j++) $sum += ord($e[$j]);
        $alg = array('sha256', 'sha384', 'sha512'); $k = hash($alg[$sum % 3], $e, true);
        if ($i >= 63 && ord($e[strlen($e) - 1]) <= $i - 31) break;
    }
    return substr($k, 0, 32);
}
function fv_hexstr($dict, $key) {
    if (preg_match('#/' . $key . '\s*<([0-9a-fA-F\s]+)>#', $dict, $m)) return hex2bin(preg_replace('/\s/', '', $m[1]));
    if (preg_match('#/' . $key . '\s*\(((?:\\\\.|[^\\\\)])*)\)#s', $dict, $m)) return stripcslashes($m[1]);
    return null;
}
function fv_filekey($enc) {
    if (!preg_match('#/R\s+6\b#', $enc) || strpos($enc, 'AESV3') === false) return null;
    $u = fv_hexstr($enc, 'U'); $ue = fv_hexstr($enc, 'UE');
    if (!$u || strlen($u) < 48 || !$ue || strlen($ue) !== 32) return null;
    if (!hash_equals(substr($u, 0, 32), fv_hash2b('', substr($u, 32, 8)))) return null;
    $ik = fv_hash2b('', substr($u, 40, 8));
    $r = openssl_decrypt($ue, 'aes-256-cbc', $ik, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", 16));
    return $r ? $r : null;
}
function fv_logo_pixels($w, $h) {
    $src = __DIR__ . '/faktura_logo.png';
    if (!function_exists('imagecreatefrompng') || !is_file($src) || $w < 10 || $h < 10 || $w > 4000 || $h > 4000) return null;
    $lg = @imagecreatefrompng($src); if (!$lg) return null;
    $lw = imagesx($lg); $lh = imagesy($lg);
    $c = imagecreatetruecolor($w, $h); imagefill($c, 0, 0, imagecolorallocate($c, 255, 255, 255));
    $k = min($w * 0.7 / $lw, $h * 0.8 / $lh); /* trochę mniejsze niż pole na logo */ $nw = (int)round($lw * $k); $nh = (int)round($lh * $k);
    imagecopyresampled($c, $lg, 0, (int)(($h - $nh) / 2), 0, 0, $nw, $nh, $lw, $lh);
    $raw = '';
    for ($y = 0; $y < $h; $y++) for ($x = 0; $x < $w; $x++) { $p = imagecolorat($c, $x, $y); $raw .= chr(($p >> 16) & 255) . chr(($p >> 8) & 255) . chr($p & 255); }
    imagedestroy($c); imagedestroy($lg);
    return $raw;
}
function fv_relogo($pdf) {
    if (!is_string($pdf) || strncmp($pdf, '%PDF', 4) !== 0 || setting('um_wf_logo') !== '1') return $pdf;
    try {
        $tp = strrpos($pdf, 'trailer'); if ($tp === false) return $pdf;
        $sx = strrpos($pdf, 'startxref'); if ($sx === false || !preg_match('/startxref\s+(\d+)/', substr($pdf, $sx), $m)) return $pdf;
        $prev = (int)$m[1];
        if (!preg_match('/<<(.*)>>\s*startxref/s', substr($pdf, $tp), $tm)) return $pdf;
        $tr = $tm[1];
        if (!preg_match('#/Root\s+(\d+\s+\d+\s+R)#', $tr, $root) || !preg_match('#/Size\s+(\d+)#', $tr, $size)) return $pdf;
        $info = preg_match('#/Info\s+(\d+\s+\d+\s+R)#', $tr, $im) ? $im[1] : '';
        $id = preg_match('#/ID\s*(\[[^\]]*\])#', $tr, $idm) ? $idm[1] : '';
        $key = null; $encRef = '';
        if (preg_match('#/Encrypt\s+(\d+)\s+(\d+)\s+R#', $tr, $em)) {
            $encRef = $em[1] . ' ' . $em[2] . ' R';
            if (!preg_match('/\n' . $em[1] . '\s+' . $em[2] . '\s+obj\s*(<<.*?>>)\s*endobj/s', $pdf, $ed)) return $pdf;
            $key = fv_filekey($ed[1]); if (!$key) return $pdf;
        }
        // słownik obrazka może mieć zagnieżdżone << >> (np. /DecodeParms) – dopuszczamy jeden poziom
        if (!preg_match_all('/\n(\d+)\s+(\d+)\s+obj\s*(<<(?:[^<>]|<<[^<>]*>>)*>>)\s*stream/s', $pdf, $all, PREG_SET_ORDER)) return $pdf;
        $all = array_values(array_filter($all, function ($o) { return (bool)preg_match('#/Subtype\s*/Image#', $o[3]); }));
        $best = null; $area = 0;
        foreach ($all as $o) {
            if (strpos($o[3], '/DeviceRGB') === false || strpos($o[3], '/SMask') !== false) continue;
            if (!preg_match('#/Width\s+(\d+)#', $o[3], $w) || !preg_match('#/Height\s+(\d+)#', $o[3], $hh)) continue;
            if ((int)$w[1] * (int)$hh[1] > $area) { $area = (int)$w[1] * (int)$hh[1]; $best = array((int)$o[1], (int)$o[2], (int)$w[1], (int)$hh[1]); }
        }
        if (!$best || $best[2] < $best[3]) return $pdf;
        list($num, $gen, $w, $hgt) = $best;
        $raw = fv_logo_pixels($w, $hgt); if ($raw === null) return $pdf;
        $data = gzcompress($raw, 9);
        if ($key) { $iv = random_bytes(16); $data = $iv . openssl_encrypt($data, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv); }
        $out = rtrim($pdf, "\r\n") . "\n";
        $off = strlen($out);
        $out .= $num . ' ' . $gen . " obj\n<< /Type /XObject /Subtype /Image /Width $w /Height $hgt /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode /Length " . strlen($data) . " >>\nstream\n" . $data . "\nendstream\nendobj\n";
        $xref = strlen($out);
        $out .= "xref\n0 1\n0000000000 65535 f \n$num 1\n" . sprintf('%010d %05d n ', $off, $gen) . "\n";
        $out .= 'trailer << /Size ' . max((int)$size[1], $num + 1) . ' /Root ' . $root[1] . ($info ? ' /Info ' . $info : '') . ($encRef ? ' /Encrypt ' . $encRef : '') . ($id ? ' /ID ' . $id : '') . ' /Prev ' . $prev . " >>\nstartxref\n" . $xref . "\n%%EOF\n";
        return $out;
    } catch (\Throwable $e) {
        return $pdf;
    }
}
