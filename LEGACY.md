# OCA Backup Bridge 0.1.0 · odzyskiwanie starszych kopii / legacy recovery

## Polski

Plik `recover-legacy.py` odczytuje format archiwum rzeczywistej wersji 0.1.0. Uruchom go przez **Python 3.9 lub nowszy** na zaufanym komputerze albo serwerze testowym. Umieść kopię pełną i wszystkie kolejne przyrosty do wybranego momentu w jednym prywatnym katalogu. Zachowaj oryginalne nazwy. Narzędzie rozpoznaje również prefiks `incoming-` dodawany po transferze w 0.1.0.

1. Wskaż ostatni ZIP, który chcesz odtworzyć. Skrypt ustali kolejność na podstawie manifestów, sprawdzi powiązania, strukturę ZIP oraz CRC i wypisze sumę SHA-256 każdego pliku.
2. Jeśli masz oryginalne sumy, przygotuj plik tekstowy z wierszami `64-znakowa-suma  oryginalna-nazwa.zip` dla wszystkich kopii w łańcuchu. Dodaj `--checksums SHA256.txt`. Suma wyliczona dopiero dziś może posłużyć jako punkt odniesienia na przyszłość. Do potwierdzenia pochodzenia archiwum potrzebna jest suma z zaufanego wcześniejszego źródła.
3. Dodaj `--output` i ścieżkę **nowego katalogu poza publicznym katalogiem WWW**, którego katalog nadrzędny już istnieje. Po sprawdzeniu wszystkich ZIP-ów skrypt odtworzy pliki, zastosuje zmiany i usunięcia oraz zapisze ostatni `database.sql`. Istniejący katalog wyjściowy powoduje zatrzymanie operacji. Skrypt nie łączy się z bazą danych.
4. Sprawdź kopię na odizolowanej instalacji z osobną bazą, nowymi danymi dostępowymi oraz wyłączonymi integracjami płatniczymi i wysyłką wiadomości. Wykonaj próbny import SQL wyłącznie do pustej bazy testowej i sprawdź zamówienia z czasu wykonania kopii. Stara wersja zapisywała bazę podczas normalnej pracy sklepu, bez gwarancji jednego spójnego momentu dla wszystkich tabel.

Zastąp przykładową nazwę i ścieżki własnymi. Domyślny limit 32 GiB dotyczy łącznego nieskompresowanego rozmiaru sprawdzanego łańcucha. Dla większej kopii podaj np. `--max-gib 100` po sprawdzeniu dostępnego miejsca.

```sh
python3 recover-legacy.py /private/old/oca-incremental-20261122-214920-Delta1.zip
python3 recover-legacy.py /private/old/oca-incremental-20261122-214920-Delta1.zip --checksums /private/old/SHA256.txt --output /private/recovery/run-001
```

Archiwa 0.1.0 mogą zawierać `wp-config.php`, dane klientów i całą zawartość bazy. Pole `oca_bridge_config` w opcjach WordPressa mogło zawierać jawne hasło FTPS i token połączenia między witrynami. Takie dane mogą również trafić do nowej kopii bazy po aktualizacji, dopóki administrator nie usunie nieużywanych sekretów z oryginalnej bazy. Przed ich usunięciem zapisz potrzebne dane w prywatnym menedżerze sekretów, przejdź na konfigurację nowej wersji, potwierdź udany transfer i obróć stare dane dostępowe. Nie publikuj kopii sklepu w repozytorium.

Stary klient odrzucał zwykły FTP nawet po wyłączeniu pola FTPS. Ustawienie TLS zapewniało użycie FTPS, a obsługa certyfikatów zależała od używanego klienta PHP. Drugą metodą była wymiana segmentów przez REST pomiędzy dwoma WordPressami 0.1.0. Ustawienia nowego transportu opisuje [instrukcja magazynu zewnętrznego](TRANSPORT.md).

## English

Use Python 3.9+ on a trusted host. Place the original full 0.1.0 backup and all dependent incrementals up to the desired point in a private directory. Preserve the filenames. The script recognizes the original sender’s filenames and the receiver’s `incoming-` prefix.

1. Point the script at the chosen final ZIP. It follows the parent and baseline entries, checks ZIP structure and CRCs, and prints each archive’s SHA-256 fingerprint.
2. Supply `--checksums` with independently retained fingerprints for every archive in the chain, one `SHA256  filename.zip` per line. A newly computed fingerprint is useful for future comparisons. Authenticity requires a trusted earlier record.
3. Provide a **new output directory outside every web root**, with an existing private parent. After validating all archives, the script restores the full files, replays changes and deletions, and writes the newest `database.sql`. It refuses an existing output directory and never executes PHP or SQL.
4. Import the SQL into an empty isolated test database. Use separate credentials and disable outbound payment, notification and mail integrations. Check recent orders against business records. Version 0.1.0 did not take a transactionally consistent database snapshot during active writes.

See the commands above. Adjust `--max-gib` for the total uncompressed chain size after checking available space. Old archives may contain `wp-config.php`, customer data, and credentials inside the WordPress option `oca_bridge_config`. A subsequent full SQL backup can retain these values until the source database is cleaned. Preserve needed credentials privately, migrate the transport configuration, verify a transfer, retire and rotate unused credentials, and keep store backups private.

The 0.1.0 implementation rejected plain FTP. It used PHP’s FTPS client, or its own WordPress-to-WordPress REST protocol with a shared token. Read [off-site transport](TRANSPORT.md) when moving to the new protocol.
