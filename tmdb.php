<?php
// Sender appens opslag videre til TMDB, så nøglen bliver på webhotellet.
// Nøglen ligger i tmdb-noegle.php, som udgiv.sh laver ud fra secreten TMDB_KEY. Den må aldrig i repoet.
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function svar($status, $fejl) {
    http_response_code($status);
    echo json_encode(['fejl' => $fejl]);
    exit;
}

// Andre websteder må ikke bruge filen fra deres sider.
$fra = isset($_SERVER['HTTP_SEC_FETCH_SITE']) ? $_SERVER['HTTP_SEC_FETCH_SITE'] : 'same-origin';
if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !in_array($fra, ['same-origin', 'none'], true)) svar(403, 'afvist');

// $_GET laver punktummer om til understreger, så "vote_count.gte" skal læses direkte.
$ind = [];
foreach (explode('&', isset($_SERVER['QUERY_STRING']) ? $_SERVER['QUERY_STRING'] : '') as $del) {
    $par = explode('=', $del, 2);
    if (count($par) === 2) $ind[urldecode($par[0])] = urldecode($par[1]);
}

// Kun de opslag, appen bruger.
$sti = isset($ind['path']) ? $ind['path'] : '';
if (!preg_match('~\A/(configuration|film|search/movie|discover/movie|genre/movie/list|watch/providers/movie|movie/[0-9]{1,9})\z~', $sti)) svar(400, 'ukendt opslag');
$tilladt = ['language', 'append_to_response', 'query', 'region', 'include_adult', 'watch_region', 'with_watch_providers',
    'with_watch_monetization_types', 'sort_by', 'vote_count.gte', 'vote_average.gte', 'with_genres', 'certification_country', 'certification', 'certification.lte', 'with_runtime.lte', 'with_runtime.gte', 'page'];
$ud = [];
foreach ($tilladt as $navn) {
    if (isset($ind[$navn]) && strlen($ind[$navn]) <= 1000) $ud[$navn] = $ind[$navn];
}

$fil = __DIR__ . '/tmdb-noegle.php';
$noegle = is_file($fil) ? include $fil : '';
if (!is_string($noegle) || $noegle === '') svar(503, 'noegle mangler');
if (!function_exists('curl_init')) svar(500, 'curl mangler i PHP');

$hoved = ['Accept: application/json'];
if (strlen($noegle) > 60) $hoved[] = 'Authorization: Bearer ' . $noegle;
else $ud['api_key'] = $noegle;

function kald($sti, $ud, $hoved) {
    $c = curl_init('https://api.themoviedb.org/3' . $sti . '?' . http_build_query($ud));
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hoved, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 15]);
    return $c;
}

// Flere film i ét kald, så appen ikke sender mange kald på én gang til webhotellet.
if ($sti === '/film') {
    if (!isset($ind['ids']) || !preg_match('~\A[0-9]{1,9}(,[0-9]{1,9}){0,19}\z~', $ind['ids'])) svar(400, 'ukendt opslag');
    $ud['append_to_response'] = 'watch/providers,release_dates';
    $m = curl_multi_init();
    $alle = [];
    foreach (array_unique(explode(',', $ind['ids'])) as $id) {
        $alle[$id] = kald('/movie/' . $id, $ud, $hoved);
        curl_multi_add_handle($m, $alle[$id]);
    }
    do {
        $s = curl_multi_exec($m, $aktive);
        if ($aktive) curl_multi_select($m, 1);
    } while ($aktive && $s === CURLM_OK);
    $film = [];
    $sidst = 0;
    foreach ($alle as $id => $c) {
        $sidst = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
        $f = $sidst === 200 ? json_decode(curl_multi_getcontent($c), true) : null;
        if ($f) {
            // Send kun de danske oplysninger videre.
            $dk = isset($f['watch/providers']['results']['DK']) ? ['DK' => $f['watch/providers']['results']['DK']] : [];
            $f['watch/providers'] = ['results' => (object) $dk];
            $datoer = isset($f['release_dates']['results']) ? $f['release_dates']['results'] : [];
            $f['release_dates'] = ['results' => array_values(array_filter($datoer, function ($d) { return $d['iso_3166_1'] === 'DK'; }))];
        }
        $film[$id] = $f;
    }
    if (!array_filter($film)) svar($sidst === 0 ? 502 : (in_array($sidst, [401, 404, 429], true) ? $sidst : 502), 'TMDB svarede ' . $sidst);
    if (!in_array(null, $film, true)) header('Cache-Control: private, max-age=3600');
    echo json_encode(['film' => (object) $film], JSON_UNESCAPED_UNICODE);
    exit;
}

$c = kald($sti, $ud, $hoved);
$krop = curl_exec($c);
$status = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
if ($krop === false || $status === 0) svar(502, 'ingen forbindelse til TMDB');
if ($status !== 200) svar(in_array($status, [401, 404, 429], true) ? $status : 502, 'TMDB svarede ' . $status);
header('Cache-Control: private, max-age=3600');
echo $krop;
