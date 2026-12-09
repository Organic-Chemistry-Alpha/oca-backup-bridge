# Prywatny magazyn kopii · Private off-site storage

## Konfiguracja PL

OCA Backup Bridge potrafi wysłać i pobrać cały łańcuch kopii przez HTTPS (WebDAV PUT/GET), FTPS z jawnym przejściem na TLS albo FTPS z TLS od początku połączenia. Przygotuj na serwerze docelowym **prywatny istniejący katalog** dla jednego sklepu i osobne konto z prawem odczytu i zapisu. Sprawdź, czy odczyt anonimowy jest wyłączony. Magazyn przechowuje pełną treść wybranych danych sklepu. Włącz szyfrowanie dysków lub obiektów na magazynie i skonfiguruj jego własną retencję. Wtyczka szyfruje transmisję, a podpisana suma kontrolna służy do zweryfikowania pochodzenia i wykrycia zmian.

Dodaj poniższe stałe do konfiguracji serwera lub do prywatnego `wp-config.php` powyżej wczytania WordPressa. Przykład pobiera wartości z czterech zmiennych środowiskowych. Ustaw je w panelu hostingu lub menedżerze sekretów. Nie wpisuj haseł w adresie ani w publicznym repozytorium.

```php
define('OCA_BRIDGE_REMOTE_URL', getenv('BRIDGE_STORAGE_URL'));
define('OCA_BRIDGE_REMOTE_USER', getenv('BRIDGE_STORAGE_USER'));
define('OCA_BRIDGE_REMOTE_PASSWORD', getenv('BRIDGE_STORAGE_PASSWORD'));
define('OCA_BRIDGE_REMOTE_KEY', getenv('BRIDGE_SIGNING_KEY'));
```

| Usługa | Przykład wartości BRIDGE_STORAGE_URL |
|---|---|
| HTTPS, WebDAV z uwierzytelnieniem Basic po TLS | `https://backup.example.org/private/store-a` |
| FTPS jawny, TLS wymagany dla obu kanałów | `ftp+tls://backup.example.org:21/store-a` |
| FTPS niejawny | `ftps://backup.example.org:990/store-a` |

Wygeneruj klucz podpisu lokalnym poleceniem `openssl rand -hex 32`. Każdy sklep powinien mieć osobny klucz. Trzymaj jego kopię oddzielnie od witryny i magazynu, np. w menedżerze sekretów. Po utracie serwera ten sam klucz jest potrzebny do potwierdzenia pochodzenia archiwów. Certyfikat i nazwa hosta są sprawdzane przy każdym połączeniu. Opcjonalna stała `OCA_BRIDGE_REMOTE_CA` wskazuje bezwzględną ścieżkę do zaufanego pliku PEM na serwerze przy użyciu własnego urzędu certyfikacji. Wymagane są PHP cURL, TLS 1.2 lub nowszy oraz kompilacja libcurl obsługująca wybrany protokół.

```sh
wp oca-bridge push <id>
wp oca-bridge pull <id>
wp oca-bridge push <id> --force
```

Zastąp `<id>` identyfikatorem z listy lokalnych kopii lub z nazwy podpisanego pliku `.receipt` w prywatnym katalogu. Zapisz identyfikator najnowszej udanej kopii razem z instrukcją odzyskiwania. Push wysyła wszystkie wymagane pokolenia, począwszy od pełnej kopii. Podpis HMAC-SHA-256 trafia do magazynu po zapisaniu archiwum i manifestu. Kolejne wywołania pomijają wcześniej potwierdzone wysyłki. Opcja `--force` ponownie wysyła obiekty po stwierdzeniu brakującego lub uszkodzonego archiwum. Lokalne usuwanie starych kopii pozostawia obiekty magazynu do dyspozycji jego administratora. Przy planowaniu retencji zachowuj pełną kopię i wszystkie wymagane przyrosty do ostatniego potrzebnego punktu.

Pull sprawdza podpis każdego pokolenia, sumy SHA-256, rozmiary i wewnętrzny manifest ZIP. Kolejne poprawne pokolenia stają się dostępne lokalnie. Błąd w następnym pokoleniu pozwala wznowić pobieranie po naprawie magazynu. Pobieranie umieszcza kopie w prywatnym katalogu Bridge. Odzyskanie plików do katalogu roboczego i zastosowanie ich na docelowej instalacji są osobnymi operacjami.

Stary token REST wersji 0.1.0 i jej archiwa korzystają z innego protokołu. Zachowaj starsze archiwa oraz instrukcję ich odzyskania. W nowej instalacji skonfiguruj powyższy magazyn i wykonaj pierwszą pełną kopię. Dostęp do S3, Google Drive, OneDrive lub Dropbox można zorganizować po stronie infrastruktury przez osobno zarządzaną zgodną bramę WebDAV. Wtyczka nie zawiera natywnych adapterów OAuth ani klienta S3.

## English configuration

Provision an existing private directory for one shop on a WebDAV HTTPS or FTPS server. Require authentication for both reading and writing. Configure the four server-side constants shown above, with a unique 32-byte signing key encoded as 64 hex characters. Keep the signing key and latest successful snapshot ID in your separate recovery records. Check the URL examples for explicit and implicit FTPS. For a private certificate authority, set `OCA_BRIDGE_REMOTE_CA` to an absolute path to the trusted PEM file. Enable provider-side encryption at rest and configure the remote retention policy. The archive and manifest contain the selected store data.

Use `wp oca-bridge push <id>` to mirror the full dependency chain. Repeated pushes skip previously committed snapshots. Use `--force` to re-upload damaged or missing objects. Use `wp oca-bridge pull <id>` on a configured recovery host. The plugin checks the HMAC-signed receipts, SHA-256 digests, byte counts and ZIP manifests before making each snapshot available. Pull writes to private Bridge storage. Site recovery subsequently takes place through the separate staging workflow. Local rotation never deletes remote objects. Preserve each full snapshot and all increments needed for the recovery point.

WebDAV requires HTTP Basic credentials carried over HTTPS. Both FTPS modes require TLS on the control and data channels. No first-party S3, Google Drive, OneDrive or Dropbox adapter is bundled. A separately managed, compatible WebDAV gateway can expose those storage backends. Version 0.1.0 used a different token-based peer protocol and archive format.
