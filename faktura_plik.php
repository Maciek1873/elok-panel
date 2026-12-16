<?php
// ELOK – PDF faktury z wFirma (tylko po zalogowaniu)
define('ELOK', 1);
require __DIR__ . '/lib.php';
require __DIR__ . '/umowy.php';
require __DIR__ . '/faktury.php';
start_session();
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
if (!logged_in()) { http_response_code(403); exit('Zaloguj się w panelu.'); }
fv_migrate_if();
$f = fv_row(isset($_GET['id']) ? (int)$_GET['id'] : 0);
if (!$f || $f['wf_id'] === null) { http_response_code(404); exit('Nie ma takiej faktury.'); }
// pliki sprzed poprawki logo (16.12.2026) pobieramy z wFirma jeszcze raz
try { if ($f['pdf_plik'] === '' || !is_file(um_dir() . '/' . $f['pdf_plik']) || filemtime(um_dir() . '/' . $f['pdf_plik']) < strtotime('2026-12-16 14:30:00')) { fv_pdf_zapisz($f['id']); $f = fv_row($f['id']); } }
catch (Exception $e) { http_response_code(502); exit($e->getMessage()); }
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . basename($f['pdf_plik']) . '"');
readfile(um_dir() . '/' . $f['pdf_plik']);
