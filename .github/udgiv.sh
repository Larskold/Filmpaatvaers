#!/usr/bin/env bash
# Lægger tmdb.php, tmdb-noegle.php, filmaften.php og index.html på webhotellet via krypteret FTP (FTPS).
# Rører kun de filer (og de midlertidige *.ny) og sletter aldrig andet.
# Mappen filmaften-data laves af filmaften.php på webhotellet. Den røres ikke her.
# Repoet er offentligt, så loggen må ikke vise mappens indhold eller loginoplysninger.
set -euo pipefail

fejl() { echo "::error::$1"; exit 1; }
trim() { printf '%s' "$1" | tr -d '[:space:]'; }

if [ -z "${FTP_SERVER:-}${FTP_USERNAME:-}${FTP_PASSWORD:-}" ]; then
  echo "::warning::Intet er lagt op. Tilføj FTP_SERVER, FTP_USERNAME og FTP_PASSWORD i GitHub under Settings > Secrets and variables > Actions."
  exit 0
fi
for navn in FTP_SERVER FTP_USERNAME FTP_PASSWORD; do
  [ -n "${!navn:-}" ] || fejl "$navn mangler. Tilføj den i GitHub under Settings > Secrets and variables > Actions."
done

server=$(trim "$FTP_SERVER")
server=${server#ftp://}
server=${server%/}
bruger=$(trim "$FTP_USERNAME")
kode=$FTP_PASSWORD
echo "::add-mask::$server"
echo "::add-mask::$bruger"

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

# Loginoplysningerne sendes til curl via stdin, så de ikke står på kommandolinjen.
ftp() {
  local login="$bruger:$kode"
  login=${login//\\/\\\\}
  login=${login//\"/\\\"}
  printf 'user = "%s"\n' "$login" |
    curl --config - --ssl-reqd --silent --show-error --connect-timeout 30 --max-time 120 "$@"
}

# Stop, hvis FTP-kontoen peger på en forkert mappe, så en anden side ikke overskrives.
# Første gang må mappen kun indeholde det, et webhotel selv lægger i en ny mappe.
# Filmpaatvaers er undermappen fra den første FTP-konto.
ftp "ftp://$server/" --output "$tmp/liste" ||
  fejl "Kunne ikke logge ind eller læse mappen (curl-fejlen står ovenfor). Tjek server, brugernavn og adgangskode."
touch "$tmp/liste"
tr -d '\r' < "$tmp/liste" | awk 'NF >= 8 { print $NF }' > "$tmp/navne"
if grep -qx 'index.html' "$tmp/navne"; then
  ftp "ftp://$server/index.html" --output "$tmp/nuvaerende.html" || fejl "Kunne ikke hente den nuværende index.html."
  grep -qE '<title>(Hvilken film[?]|Film på tværs)' "$tmp/nuvaerende.html" ||
    fejl "index.html i FTP-kontoens mappe er ikke Hvilken film?. Intet er ændret. Brug en FTP-konto, der peger på mappen for filmpaatvaers.grasberger.dk."
elif andet=$(grep -vxE '\.|\.\.|\.well-known|cgi-bin|\.htaccess|\.user\.ini|php\.ini|[0-9]{3}\.shtml|\.ftpquota|error_log|index\.html\.ny|(tmdb|tmdb-noegle|filmaften)\.php(\.ny)?|filmaften-data|Filmpaatvaers' "$tmp/navne"); then
  # Vis kun navne, som er ens på alle webhoteller. Resten tælles bare.
  kendte=$(grep -xE 'public_html|www|mail|etc|logs|tmp|ssl|filmpaatvaers\.grasberger\.dk|index\.php|default\.(html|php)|favicon\.ico|robots\.txt' <<<"$andet" | paste -sd, || true)
  fejl "FTP-kontoens mappe indeholder $(wc -l <<<"$andet") ukendte navne. Genkendt: ${kendte:-ingen}. Intet er ændret. Brug en FTP-konto, der peger på mappen for filmpaatvaers.grasberger.dk."
fi

# Upload under et midlertidigt navn og omdøb, så besøgende aldrig får en halv fil.
laeg_op() {
  ftp --upload-file "$1" "ftp://$server/$2.ny" \
    --quote "-RNFR $2.ny" --quote "-RNTO $2" ||
    fejl "Upload af $2 mislykkedes. En eventuel gammel version ligger der stadig."
  echo "$2 er lagt op."
}

# Nøglen kontrolleres, før den skrives i en PHP-fil. Filen viser intet, hvis nogen åbner den.
noegle=$(trim "${TMDB_KEY:-}")
if [ -n "$noegle" ]; then
  echo "::add-mask::$noegle"
  [[ $noegle =~ ^([0-9a-fA-F]{32}|eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)$ ]] ||
    fejl "TMDB_KEY ligner ikke en TMDB-nøgle. Brug API Key (32 tegn) eller API Read Access Token (begynder med eyJ)."
  printf "<?php return '%s';\n" "$noegle" > "$tmp/noegle.php"
  laeg_op tmdb.php tmdb.php
  laeg_op "$tmp/noegle.php" tmdb-noegle.php
else
  laeg_op tmdb.php tmdb.php
  echo "::warning::TMDB_KEY mangler, så appen beder stadig om en nøgle i browseren."
fi
laeg_op filmaften.php filmaften.php
laeg_op index.html index.html

# Kontrollér, at besøgende får den nye version.
kode_http=000
for forsoeg in 1 2 3 4 5; do
  kode_http=$(curl --silent --location --max-time 30 --output "$tmp/online.html" \
    --write-out '%{http_code}' "$SITE_URL?v=$(date +%s)" || true)
  if [ "$kode_http" = 200 ] && cmp -s index.html "$tmp/online.html"; then
    echo "$SITE_URL viser den nye version."
    tmdb=$(curl --silent --max-time 30 --write-out ' %{http_code}' "${SITE_URL}tmdb.php?path=/configuration" || true)
    case "$tmdb" in
      *'"images"'*' 200') echo "tmdb.php får svar fra TMDB." ;;
      *'noegle mangler'*) echo "tmdb.php kører, men mangler nøglen." ;;
      *'"fejl"'*' 401') fejl "TMDB afviste TMDB_KEY. Ret den i GitHub." ;;
      *) echo "::warning::tmdb.php kunne ikke kontrolleres (svar: ${tmdb: -3})." ;;
    esac
    exit 0
  fi
  [ "$forsoeg" = 5 ] || sleep "${VENT:-10}"
done
touch "$tmp/online.html"
[ "$kode_http" != 404 ] ||
  fejl "Filen er lagt op, men $SITE_URL svarer 404. FTP-kontoens mappe er ikke den mappe, som adressen viser. Ret mappen på webhotellet."
# Webhotellets robotbeskyttelse kan svare i stedet for siden. Den omgår vi ikke.
if [ "$kode_http" != 200 ] || grep -q '<title>One moment, please' "$tmp/online.html"; then
  echo "::warning::Filen er lagt op, men $SITE_URL kunne ikke kontrolleres (svar: $kode_http). Åbn siden i en browser for at tjekke den."
  exit 0
fi
fejl "Filen er lagt op, men $SITE_URL viser en anden version. Tjek FTP-kontoens mappe."
