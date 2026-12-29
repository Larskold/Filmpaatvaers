# Film på tværs

Søg efter en film, og se, om den ligger på en af dine streamingtjenester i Danmark.

Appen er én fil, `index.html`. Den kræver en gratis TMDB-nøgle, som indtastes i appen og kun gemmes i browseren. Læg aldrig nøglen i dette repository.

Data om, hvor film kan ses, kommer fra JustWatch via TMDB.
This product uses the TMDB API but is not endorsed or certified by TMDB.

## Udgivelse

Når `index.html` ændres på `main`, lægger GitHub Actions den på filmpaatvaers.grasberger.dk via krypteret FTP. Det kræver tre secrets under **Settings > Secrets and variables > Actions**: `FTP_SERVER`, `FTP_USERNAME` og `FTP_PASSWORD`. Brug en FTP-konto, der kun har adgang til underdomænets mappe.
