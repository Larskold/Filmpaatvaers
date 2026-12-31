<?php
// Fælles filmaften: deltagerne foreslår film og giver dem 0-5 point. Højeste gennemsnit vinder.
// Hver aften ligger i sin egen fil i filmaften-data/, som kun findes på webhotellet.
// Reglerne håndhæves her og ikke kun i browseren.
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

const MAPPE = __DIR__ . '/filmaften-data';
const VAGT = "<?php exit; ?>\n"; // Åbner nogen filen direkte, er svaret tomt.
const DAGE = 60;

class Fejl extends Exception {}
function fejl($tekst, $status = 400) { throw new Fejl($tekst, $status); }
function ud($data) { echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); }
function tekst($v, $max, $navn) {
    if (!is_string($v)) fejl("$navn mangler.");
    $v = trim(preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $v) ?? '');
    if ($v === '') fejl("$navn mangler.");
    if (preg_match('/\A.{1,' . $max . '}\z/u', $v) !== 1) fejl("$navn må højst være på $max tegn.");
    return $v;
}
function smaa($s) { return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s); }
function gem($h, $a) {
    // JSON_HEX_TAG: "<?" i en titel må aldrig kunne læses som PHP.
    $json = json_encode($a, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) fejl('Kunne ikke gemme.', 500);
    rewind($h);
    if (fwrite($h, VAGT . $json) !== strlen(VAGT . $json)) fejl('Kunne ikke gemme.', 500);
    ftruncate($h, strlen(VAGT . $json));
    fflush($h);
}
function ny_deltager(&$a, $navn) {
    foreach ($a['deltagere'] as $d) if (smaa($d['navn']) === smaa($navn)) fejl('Navnet er allerede i brug. Vælg et andet.');
    if (count($a['deltagere']) >= 30) fejl('Der er ikke plads til flere deltagere.');
    $token = bin2hex(random_bytes(16));
    $id = 'd' . ++$a['taeller'];
    $a['deltagere'][$id] = ['navn' => $navn, 'token' => hash('sha256', $token), 'faerdig' => false];
    return [$id, $token];
}

// Så mange film mangler deltageren at give point. Egne film og den, man har nedlagt veto mod, tæller ikke med.
function mangler($a, $mig) {
    $n = 0;
    foreach ($a['film'] as $id => $f) {
        if ($f['af'] !== $mig && !isset($a['stemmer'][$mig][$id]) && ($a['veto'][$mig] ?? 0) !== $id) $n++;
    }
    return $n;
}

// Rækkefølgen: film uden veto først, så højeste gennemsnit. Har alle film fået veto, går færrest vetoer forud.
// Kun afgivne stemmer tæller, så ingen film taber på, at den, der foreslog den, ikke må stemme.
function stilling($a) {
    $alle = [];
    foreach ($a['film'] as $id => $f) {
        $p = [];
        foreach ($a['stemmer'] as $s) if (isset($s[$id])) $p[] = $s[$id];
        $alle[$id] = ['id' => $id, 'sum' => array_sum($p), 'antal' => count($p), 'veto' => count(array_keys($a['veto'] ?? [], $id, true)), 'titel' => $f['titel']];
    }
    uasort($alle, function ($x, $y) { return bedre($x, $y) ?: strcmp($x['titel'], $y['titel']); });
    return $alle;
}
function bedre($x, $y) {
    // Brøkerne ganges over kors, så afrunding ikke kan afgøre noget. Film uden stemmer kommer efter film med.
    return $x['veto'] <=> $y['veto'] ?: ($y['antal'] > 0) <=> ($x['antal'] > 0) ?: $y['sum'] * $x['antal'] <=> $x['sum'] * $y['antal'];
}

// Afslutter afstemningen og trækker lod, hvis flere film står lige. Lodtrækningen gemmes, så alle ser samme vinder,
// og den gentages kun, hvis det er andre film, der står lige.
function afslut(&$a) {
    $a['fase'] = 'slut';
    $alle = stilling($a);
    $top = reset($alle);
    $brugt = array_sum(array_column($alle, 'antal')) + array_sum(array_column($alle, 'veto'));
    $bedste = $brugt ? array_keys(array_filter($alle, function ($x) use ($top) { return bedre($x, $top) === 0; })) : [];
    sort($bedste);
    if (($a['lod']['mellem'] ?? null) !== $bedste) $a['lod'] = ['mellem' => $bedste, 'film' => $bedste ? $bedste[random_int(0, count($bedste) - 1)] : 0];
}

// Det, en deltager må se. Andres stemmer og vetoer sendes aldrig, og resultatet sendes først, når afstemningen er slut.
function vis($a, $mig) {
    $slut = $a['fase'] === 'slut';
    if ($slut && !isset($a['lod'])) afslut($a);
    $film = [];
    foreach ($slut ? stilling($a) : $a['film'] as $id => $r) {
        $f = $a['film'][$id];
        $ud = ['id' => $id, 'titel' => $f['titel'], 'aar' => $f['aar'], 'poster' => $f['poster'],
            'af' => $a['deltagere'][$f['af']]['navn'], 'min' => $f['af'] === $mig];
        if ($a['fase'] === 'stem') {
            $ud['mine'] = $a['stemmer'][$mig][$id] ?? null;
            $ud['veto'] = ($a['veto'][$mig] ?? 0) === $id;
        }
        if ($slut) $ud += ['snit' => $r['antal'] ? round($r['sum'] / $r['antal'], 2) : null, 'antal' => $r['antal'], 'vetoer' => $r['veto'],
            'vinder' => $a['lod']['film'] === $id, 'lige' => count($a['lod']['mellem']) > 1 && in_array($id, $a['lod']['mellem'], true)];
        $film[] = $ud;
    }
    if ($slut) usort($film, function ($x, $y) { return $y['vinder'] <=> $x['vinder']; });
    $delt = [];
    foreach ($a['deltagere'] as $id => $d) $delt[] = ['navn' => $d['navn'], 'vaert' => $id === $a['vaert'], 'mig' => $id === $mig, 'faerdig' => $d['faerdig']];
    return ['v' => $a['v'], 'navn' => $a['navn'], 'fase' => $a['fase'], 'maks' => $a['maks'] ?? 3, 'vaert' => $mig === $a['vaert'], 'deltagere' => $delt, 'film' => $film];
}

function opret($ind) {
    $navn = tekst($ind['navn'] ?? null, 60, 'Navnet på aftenen');
    $dit = tekst($ind['deltager'] ?? null, 30, 'Dit navn');
    $maks = $ind['maks'] ?? 3;
    if (!is_int($maks) || $maks < 1 || $maks > 5) fejl('Vælg højst 1 til 5 film per person.');
    if (!is_dir(MAPPE) && !mkdir(MAPPE, 0700) && !is_dir(MAPPE)) fejl('Webhotellet kan ikke gemme filmaftener.', 500);
    if (!is_file(MAPPE . '/.htaccess')) file_put_contents(MAPPE . '/.htaccess', "Require all denied\n");
    $filer = glob(MAPPE . '/aften-*.php') ?: [];
    foreach ($filer as $i => $f) if (filemtime($f) < time() - DAGE * 86400) { unlink($f); unset($filer[$i]); }
    if (count($filer) >= 500) fejl('Der er for mange filmaftener lige nu.', 503);
    $id = bin2hex(random_bytes(8));
    $a = ['v' => 1, 'taeller' => 0, 'navn' => $navn, 'fase' => 'forslag', 'maks' => $maks, 'vaert' => 'd1', 'deltagere' => [], 'film' => [], 'stemmer' => [], 'veto' => []];
    [$mig, $token] = ny_deltager($a, $dit);
    $h = fopen(MAPPE . "/aften-$id.php", 'x+');
    if (!$h || !flock($h, LOCK_EX)) fejl('Webhotellet kan ikke gemme filmaftener.', 500);
    gem($h, $a);
    fclose($h);
    ud(['aften' => $id, 'mig' => $mig, 'token' => $token, 'data' => vis($a, $mig)]);
}

function handling($ind) {
    $id = $ind['aften'] ?? '';
    if (!is_string($id) || !preg_match('/\A[0-9a-f]{16}\z/', $id)) fejl('Linket er ikke gyldigt.', 404);
    $fil = MAPPE . "/aften-$id.php";
    $h = is_file($fil) ? fopen($fil, 'r+') : false;
    if (!$h) fejl('Filmaftenen findes ikke længere.', 404);
    if (!flock($h, LOCK_EX)) fejl('Prøv igen om lidt.', 503);
    $a = json_decode(substr(stream_get_contents($h), strlen(VAGT)), true);
    if (!is_array($a)) fejl('Filmaftenen kan ikke læses.', 500);
    $hvad = $ind['handling'];

    if ($hvad === 'info') { ud(['navn' => $a['navn'], 'fase' => $a['fase'], 'deltagere' => count($a['deltagere'])]); return; }
    if ($hvad === 'deltag') {
        if ($a['fase'] === 'slut') fejl('Afstemningen er slut.');
        [$mig, $token] = ny_deltager($a, tekst($ind['deltager'] ?? null, 30, 'Dit navn'));
        $a['v']++;
        gem($h, $a);
        ud(['aften' => $id, 'mig' => $mig, 'token' => $token, 'data' => vis($a, $mig)]);
        return;
    }

    $mig = is_string($ind['mig'] ?? null) ? $ind['mig'] : '';
    $token = is_string($ind['token'] ?? null) ? $ind['token'] : '';
    if (!isset($a['deltagere'][$mig]) || !hash_equals($a['deltagere'][$mig]['token'], hash('sha256', $token))) fejl('Du er ikke med i denne filmaften på denne enhed.', 403);
    $vaert = $mig === $a['vaert'];
    $film = is_int($ind['film'] ?? null) ? $ind['film'] : 0;

    if ($hvad === 'slet') {
        if (!$vaert) fejl('Kun værten kan slette filmaftenen for alle.', 403);
        if (!unlink($fil)) fejl('Filmaftenen kunne ikke slettes. Prøv igen.', 500);
        ud(['slettet' => true]);
        return;
    }
    if ($hvad === 'hent') {
        if (($ind['v'] ?? 0) === $a['v']) { ud(['uaendret' => true]); return; }
    } else {
        if ($hvad === 'foreslaa') {
            if ($a['fase'] !== 'forslag') fejl('Der er lukket for forslag.');
            if ($film < 1) fejl('Filmen mangler.');
            if (isset($a['film'][$film])) fejl($a['film'][$film]['af'] === $mig ? 'Du har allerede foreslået filmen.' : $a['deltagere'][$a['film'][$film]['af']]['navn'] . ' har allerede foreslået filmen.');
            if (count(array_filter($a['film'], function ($f) use ($mig) { return $f['af'] === $mig; })) >= ($a['maks'] ?? 3)) fejl('Du har brugt alle dine forslag. Fjern en film for at foreslå en anden.');
            $aar = $ind['aar'] ?? '';
            $poster = $ind['poster'] ?? '';
            $a['film'][$film] = ['titel' => tekst($ind['titel'] ?? null, 200, 'Titlen'),
                'aar' => is_string($aar) && preg_match('/\A\d{4}\z/', $aar) ? $aar : '',
                'poster' => is_string($poster) && preg_match('~\A/[\w-]{1,60}\.(jpg|png)\z~', $poster) ? $poster : '', 'af' => $mig];
            $a['deltagere'][$mig]['faerdig'] = false;
        } elseif ($hvad === 'fjern') {
            if ($a['fase'] !== 'forslag') fejl('Der er lukket for forslag.');
            if (!isset($a['film'][$film]) || ($a['film'][$film]['af'] !== $mig && !$vaert)) fejl('Du kan kun fjerne dine egne film.', 403);
            unset($a['film'][$film]);
            foreach ($a['stemmer'] as $d => $s) unset($a['stemmer'][$d][$film]);
            $a['veto'] = array_filter($a['veto'] ?? [], function ($v) use ($film) { return $v !== $film; });
        } elseif ($hvad === 'stem') {
            if ($a['fase'] !== 'stem') fejl('Der er ikke åbent for afstemning.');
            if (!isset($a['film'][$film])) fejl('Filmen er ikke med.');
            if ($a['film'][$film]['af'] === $mig) fejl('Du kan ikke stemme på din egen film.', 403);
            $p = $ind['point'] ?? null;
            if (!is_int($p) || $p < 0 || $p > 5) fejl('Du kan give 0 til 5 point.');
            $a['stemmer'][$mig][$film] = $p;
        } elseif ($hvad === 'veto') {
            // Ét veto hver. Film 0 trækker det tilbage, og en ny film flytter det.
            if ($a['fase'] !== 'stem') fejl('Der er ikke åbent for afstemning.');
            if ($film !== 0 && !isset($a['film'][$film])) fejl('Filmen er ikke med.');
            if ($film !== 0 && $a['film'][$film]['af'] === $mig) fejl('Du kan ikke nedlægge veto mod din egen film.', 403);
            unset($a['veto'][$mig]);
            if ($film !== 0) $a['veto'][$mig] = $film;
            if (mangler($a, $mig)) $a['deltagere'][$mig]['faerdig'] = false;
        } elseif ($hvad === 'faerdig') {
            if ($a['fase'] === 'slut') fejl('Afstemningen er slut.');
            $ja = ($ind['faerdig'] ?? null) === true;
            if ($ja && $a['fase'] === 'stem' && ($n = mangler($a, $mig))) fejl("Du mangler at give point til $n film.");
            $a['deltagere'][$mig]['faerdig'] = $ja;
            // Når alle har stemt, kommer resultatet af sig selv.
            if ($a['fase'] === 'stem' && !in_array(false, array_column($a['deltagere'], 'faerdig'), true)) afslut($a);
        } elseif ($hvad === 'fase') {
            if (!$vaert) fejl('Kun værten kan gå videre.', 403);
            $til = $ind['fase'] ?? '';
            if (!in_array($a['fase'] . '>' . (is_string($til) ? $til : ''), ['forslag>stem', 'stem>forslag', 'stem>slut', 'slut>stem'], true)) fejl('Aftenen er allerede gået videre.');
            if ($til === 'stem' && count($a['film']) < 2) fejl('Der skal være mindst to film at stemme om.');
            if ($til === 'stem' && count($a['deltagere']) < 2) fejl('Der skal være mindst to deltagere.');
            if ($til === 'slut') afslut($a);
            $a['fase'] = $til;
            foreach ($a['deltagere'] as $d => $x) $a['deltagere'][$d]['faerdig'] = false;
        } else fejl('Ukendt handling.');
        $a['v']++;
        gem($h, $a);
    }
    ud(['data' => vis($a, $mig)]);
}

try {
    $fra = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $fra !== 'same-origin' || strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) fejl('Afvist.', 403);
    $ind = json_decode(file_get_contents('php://input', false, null, 0, 5000), true);
    if (!is_array($ind) || !is_string($ind['handling'] ?? null)) fejl('Ukendt handling.');
    $ind['handling'] === 'opret' ? opret($ind) : handling($ind);
} catch (Fejl $e) {
    http_response_code($e->getCode());
    ud(['fejl' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    ud(['fejl' => 'Noget gik galt på webhotellet.']);
}
