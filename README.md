<p align="center"><a href="https://organicchemistryalpha.com/"><img src="organic-chemistry-alpha-banner.svg" width="1152" alt="Organic Chemistry Alpha"></a></p>
<p align="center"><a href="https://github.com/Organic-Chemistry-Alpha/ocamol-solana-guide"><img src="ocamol-mainnet.webp" width="960" alt="OCAMOL na Solana Mainnet / OCAMOL on Solana Mainnet"></a></p>
<p align="center"><a href="https://github.com/Organic-Chemistry-Alpha/ocamol-solana-guide"><img src="alphacoin-avatar.webp" width="384" alt="Moneta OCAMOL / OCAMOL coin"></a></p>
<p align="center"><a href="https://github.com/Organic-Chemistry-Alpha/oca-universal-store-engine"><img src="oca-universal-store-engine-en.webp" width="1152" alt="OCA Universal Store Engine · English"></a></p>
<p align="center"><a href="https://github.com/Organic-Chemistry-Alpha/oca-universal-store-engine"><img src="oca-universal-store-engine-pl.webp" width="1152" alt="OCA Universal Store Engine · Polski"></a></p>
<p align="center"><a href="bridge-pl.mp4?raw=true"><img src="bridge-pl.webp" width="1152" alt="OCA Backup Bridge i narzędzia sklepu · polski film MP4"></a></p>
<p align="center"><a href="bridge-en.mp4?raw=true"><img src="bridge-en.webp" width="1152" alt="OCA Backup Bridge and Store Tools · English MP4"></a></p>

# OCA Backup Bridge & Store Tools

**[Pobierz instalator WordPress / Download the plugin ZIP](oca-backup-bridge-1.0.0.zip?raw=true)** · [Film PL](bridge-pl.mp4?raw=true) · [English film](bridge-en.mp4?raw=true) · [Instalacja i odzyskiwanie / Setup and recovery](INSTALL.md)

## Polski

Wtyczka łączy kopie zapasowe sklepu z kontrolą katalogu, SEO i ścieżki zakupowej. Rozpoznaje wybraną branżę OCA Universal Store Engine. Po zmianie np. z obuwia na elektronikę raport przechodzi na właściwy katalog, a kopia bazy danych nadal obejmuje dane wszystkich zainstalowanych profili.

| Narzędzie | Co robi |
|---|---|
| Kopie pełne i przyrostowe | Zapisuje zawartość wybranych obszarów. Kolejna kopia przechowuje zmienione pliki i informację potrzebną do odtworzenia usunięć. Przy włączonej bazie każdy punkt zawiera pełny eksport SQL tabel witryny. |
| Harmonogram i ręczne sterowanie | Domyślnie wykonuje kopię codziennie, nową pełną co siedem przebiegów, i utrzymuje trzy pełne cykle. Administrator może zmienić zakres, częstotliwość, retencję i moduły lub tworzyć kopie wyłącznie ręcznie. |
| Odzyskiwanie i kontrola | Weryfikuje manifest i SHA-256. Składa wybrany punkt w osobnym prywatnym katalogu. Opcjonalna tygodniowa próba odtwarza pliki i zrzut SQL, po czym usuwa własną kopię roboczą. |
| Magazyn zewnętrzny | Opcjonalnie wysyła podpisane zestawy do skonfigurowanego serwera HTTPS WebDAV lub FTPS. WP-CLI umożliwia pobranie całego łańcucha na host odzyskiwania. [Konfiguracja](TRANSPORT.md) |
| Katalog i SEO | Kontrola w tle wykrywa brak ceny, SKU, opisu, zdjęcia oraz tekstu alternatywnego. Jeśli metadanymi nie zarządza inna obsługiwana wtyczka SEO, Bridge może utworzyć opis meta z treści opublikowanego produktu. |
| Struktura i zakupy | Pomaga przygotować brakujące strony WooCommerce i szkice pomocy. Udostępnia kupującemu odnośniki do katalogu, koszyka, kasy, konta i opublikowanych stron pomocy. Bramki, ceny, cła, podatki i przewoźników konfiguruje sprzedawca. |
| Ochrona i obciążenie | Raport sprawdza m.in. ustawienia sklepu, pamięć obiektową i objętość automatycznie ładowanych opcji. Moduł ochrony wyłącza edytory kodu w panelu i pingbacki XML-RPC oraz dodaje właściwe dyrektywy dla prywatnych stron zakupowych. Audyt produktów działa partiami w tle. |

Panel: **Narzędzia → OCA Backup Bridge**. Wtyczka zapisuje rezultat ostatniej kopii, próby odzyskania, kontroli i wysyłki. Powiadomienia e-mail i zdalne przesyłanie wymagają konfiguracji. Pliki ZIP z rzeczywistymi danymi sklepu należy przechowywać w prywatnym magazynie. To repozytorium udostępnia instalator wtyczki.

### Co oznacza odtworzenie

W panelu polecenie **Odtwórz prywatnie** buduje nowy katalog z odzyskanymi plikami oraz zrzutem SQL, jeśli kopia obejmowała bazę. Administrator sprawdza wynik na odizolowanej instalacji. Przed przełączeniem działającego sklepu trzeba uwzględnić zamówienia złożone od czasu wykonania wybranego punktu.

[Instrukcja odtworzenia](INSTALL.md) · [Automatyczny import SQL do pustej bazy stagingowej](RESTORE.md) · [Obsługa wcześniejszych archiwów 0.1.0](LEGACY.md) · [Integracje z narzędziami sklepu](INTEGRATIONS.md) · [Sumy kontrolne plików do pobrania](SHA256SUMS.txt)

### Jak sprawdzono instalator

Ten sam ZIP dostępny do pobrania został zainstalowany przez natywny instalator WordPressa 7.2. Test na WooCommerce 11.3.1, OCA Engine 1.1.1, PHP 8.4.27 i MariaDB 11.8.9 objął wszystkie 18 profili i 72 różne produkty. Odtworzono pełną kopię z przyrostem do nowego katalogu i bazy. Potwierdzono poprawność zmienionych oraz usuniętych plików, danych binarnych, wartości dziesiętnych i SQL NULL. Program odrzucił celowo uszkodzony plik i ponowny import do zajętej bazy. Ten sam instalator przeszedł także [test odtwarzania na MySQL 8.0](https://github.com/Organic-Chemistry-Alpha/oca-backup-bridge/actions/runs/48344130020). Sprawdzono harmonogram, próbę tygodniową i przesyłanie do odrębnego magazynu HTTPS. Testy transferu FTPS przeprowadzono na prywatnym serwerze testowym w trybie jawnym i niejawnym. [Kod źródłowy wtyczki](oca-backup-bridge/) · [Scenariusz integracyjny](verify.php) · [Przebiegi MySQL 8 w GitHub Actions](https://github.com/Organic-Chemistry-Alpha/oca-backup-bridge/actions/workflows/test.yml)

### Wycena wykonania przez firmę

**32 000–66 000 zł netto** to szacowany koszt odtworzenia rozwiązania przez polską firmę. Model przyjmuje 160–264 godziny przy stawce 200–250 zł netto za godzinę. Instalator jest bezpłatny. [Zakres prac, stawki i wyłączenia PL/EN](VALUATION.md)

## English

OCA Backup Bridge combines private backups and recovery with a catalogue audit, SEO metadata, shopping navigation and local security controls. It follows the active OCA industry profile and also supports a standalone WooCommerce shop. Site backups cover the selected WordPress files and the site's prefixed InnoDB tables across all installed profiles.

Open **Tools → OCA Backup Bridge** to choose an hourly, twice-daily, daily, weekly or manual schedule. Pick the file areas, database scope, full-backup cadence and number of complete backup chains to retain. The dashboard can verify a point, reconstruct it under a new private directory, schedule a weekly rehearsal, or mirror backups to a separately configured private WebDAV or FTPS server.

Store tools check visible products in the active catalogue in small batches, identify missing product data and help shoppers reach the store's native cart, checkout and account pages. Optional structure automation prepares missing store pages and draft help content. Customers complete payment through WooCommerce. Configure outside integrations and payment services using the merchant’s own accounts.

**Estimated Polish agency rebuild cost: PLN 32,000–66,000 excluding VAT.** [Detailed estimate](VALUATION.md) · [Installation and recovery](INSTALL.md#english) · [External storage](TRANSPORT.md) · [Legacy recovery](LEGACY.md) · [Optional integrations](INTEGRATIONS.md)

The downloadable ZIP passed a fresh WordPress install, 18 profile checks and a restore into a second MariaDB database. The suite also checked inherited, changed and deleted files, shopping links, weekly schedules, HTTPS mirroring, corruption detection and rejection of an occupied staging target. [Browse the source](oca-backup-bridge/) · [See the MySQL 8 integration runs](https://github.com/Organic-Chemistry-Alpha/oca-backup-bridge/actions/workflows/test.yml).

The plugin source is included in the installer and licensed under GPL-2.0-or-later. Brand artwork belongs to the Organic Chemistry Alpha project. Standard WordPress, WooCommerce and third-party plugins keep their own licenses. [License](LICENSE)
