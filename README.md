# Film på tværs

Søg efter en film, og se, om den ligger på en af dine streamingtjenester i Danmark.

Appen er én fil, `index.html`. På webhotellet slår `tmdb.php` op hos TMDB med nøglen fra secreten `TMDB_KEY`. Uden den fil beder appen om en nøgle, som kun gemmes i browseren. Læg aldrig nøglen i dette repository.

Data om, hvor film kan ses, kommer fra JustWatch via TMDB.
This product uses the TMDB API but is not endorsed or certified by TMDB.

## Udgivelse

Når `index.html` ændres på `main`, lægger GitHub Actions den på filmpaatvaers.grasberger.dk via krypteret FTP. Det kræver tre secrets under **Settings > Secrets and variables > Actions**: `FTP_SERVER`, `FTP_USERNAME` og `FTP_PASSWORD`. Brug en FTP-konto, der kun har adgang til underdomænets mappe.

## Filmaften

`filmaften.php` gemmer fælles filmaftener i mappen `filmaften-data/` på webhotellet. Mappen må ikke i repoet, og uploaden rører den ikke. Aftener slettes, når der ikke er sket noget i 60 dage.
