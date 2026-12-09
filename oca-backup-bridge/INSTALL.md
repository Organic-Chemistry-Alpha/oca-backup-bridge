# OCA Backup Bridge 1.0.0

## Polski

1. Przygotuj pojedynczą instalację WordPress 6.9+ na serwerze Linux/POSIX z PHP 8.3+ i ZipArchive. Kopie SQL wymagają MySQL/MariaDB, mysqli i tabel InnoDB. WooCommerce dodaje kontrolę zakupów. Aby korzystać z branż, aktywuj OCA Universal Store Engine oraz wybrany profil.
2. Przygotuj prywatny katalog należący do użytkownika PHP z prawami 0700, na woluminie z miejscem na kopię oraz jedną próbę odzyskiwania. Musi znajdować się poza wszystkimi katalogami serwowanymi przez WWW. Określ jego bezwzględną ścieżkę w konfiguracji WordPressa, np. `define('OCA_BRIDGE_STORAGE', '/srv/private/shop-a-bridge');`. Przy uruchamianiu przez WWW wtyczka może też wykorzystać zapisywalny katalog nadrzędny poza wykrytym katalogiem publicznym. Osobne sklepy powinny mieć własne katalogi.
3. Wybierz **Wtyczki → Dodaj wtyczkę → Wyślij wtyczkę na serwer**. Zainstaluj plik `oca-backup-bridge-1.0.0.zip` i włącz go. Przy aktualizacji 0.1.0 wykorzystaj funkcję podmiany wtyczki. Stare archiwa mają osobną [instrukcję odzyskiwania](LEGACY.md).
4. W **Narzędzia → OCA Backup Bridge** wybierz źródła i kliknij **Nowa pełna kopia**. Sprawdź integralność punktu. Wybierz **Odtwórz prywatnie** i zanotuj wyświetloną ścieżkę. Do dyspozycji są też skróty WP-CLI przedstawione poniżej.
5. Ustal częstotliwość i retencję. Domyślna konfiguracja nowej instalacji obejmuje media, motywy, wtyczki, pozostałą zawartość wp-content i bazę. Plik wp-config.php wymaga osobnego zaznaczenia, ponieważ może zawierać hasła i klucze. Po zmianie źródeł kolejny cykl zaczyna się pełną kopią.
6. Uruchom kontrolę sklepu. Raport odsyła do produktów wymagających uzupełnienia. Moduł struktury można włączyć dla nowych sklepów. Przejrzyj treści pomocy przed publikacją. Do osadzenia nawigacji w wybranym miejscu służy shortcode `[oca_store_tools]`.
7. Jeśli potrzebujesz odporności na utratę serwera, skonfiguruj drugą lokalizację i sprawdź pobranie całego łańcucha. Zdalny transfer wymaga PHP cURL. Pliki lokalne i zdalne mogą zawierać dane klientów i zamówień. Utrzymuj kontrolę dostępu i szyfrowanie dysków po stronie hostingu oraz magazynu. [Konfiguracja zdalna](TRANSPORT.md)

### Próbne odzyskanie

**Odtwórz prywatnie** weryfikuje łańcuch i wypakowuje jego stan do nowego podkatalogu `recoveries/`. Zmień plik testowy, dodaj drugi i usuń trzeci pomiędzy dwiema kopiami. Odtwórz drugi punkt i sprawdź wszystkie trzy wyniki. Tygodniowa automatyczna próba sprawdza pliki oraz zrzut SQL i usuwa tylko własny wynik testowy. Ręczne odtworzenia pozostają w prywatnym katalogu do przejrzenia.

Na **odizolowanym stagingu** zainstaluj odpowiednią wersję WordPressa. Przenieś odzyskane wybrane katalogi wp-content i zaimportuj `database.sql` do **nowej pustej bazy** z uprawnieniami tylko do niej. Ustaw konfigurację stagingu i oryginalny prefiks tabel. Przed pierwszym otwarciem wyłącz wychodzące e-maile, webhooki i prawdziwe integracje płatnicze oraz ustaw adres stagingu. Dla sklepu sprawdź katalog aktywnej branży, panel administratora, koszyk, konta i ostatnie zamówienia. Konkretne daty porównuj z chwilą wykonania kopii. Pełne wdrożenie odzyskanego sklepu wymaga zaplanowania przerwy w zapisach oraz decyzji o przełączeniu ruchu.

### Automatyzacja i zakres

WP-Cron uruchamia zadania po nadejściu ruchu. Przy małym ruchu użyj harmonogramu hostingu, np. cyklicznego `wp cron event run --due-now` z konta właściciela witryny i właściwą ścieżką WordPressa. Przy archiwach przekraczających limity czasu panelu korzystaj z WP-CLI. Przetestuj czas, obciążenie, dostępną przestrzeń i retencję na danych porównywalnych z produkcją. [WP-Cron](https://developer.wordpress.org/plugins/cron/)

Pliki systemowe WordPressa można odtworzyć z jego oficjalnej dystrybucji. Archiwa obejmują wybrane lokalne źródła. Media wyłącznie w zewnętrznym magazynie, konfiguracja serwera WWW, DNS, certyfikaty, zadania systemu operacyjnego i zewnętrzne usługi wymagają osobnego zabezpieczenia. Baza jest odczytywana w spójnej transakcji InnoDB. Aktywne zapisy plików i zmiany w bazie przebiegają niezależnie, dlatego przy wymaganiu wspólnego punktu w czasie zaplanuj wstrzymanie zapisów podczas kopii. Własne widoki, triggery, procedury czy tabele innych silników bazodanowych wymagają odpowiednich narzędzi hostingu. Symlinki i katalogi techniczne są pomijane. Lokalny SHA-256 wykrywa uszkodzenia względem manifestu; w zdalnym magazynie pochodzenie zestawu dodatkowo potwierdza podpis oparty na oddzielnym kluczu. [Dokumentacja kopii WordPressa](https://developer.wordpress.org/advanced-administration/security/backup/)

Opcjonalne polecenie **wp oca-bridge restore-db ID** sprawdza pochodzenie SQL i importuje dane do oddzielnej, pustej bazy stagingowej z ograniczonym kontem. [Konfiguracja odzyskiwania bazy PL/EN](RESTORE.md)

### WP-CLI

```bash
wp oca-bridge create --full
wp oca-bridge create
wp oca-bridge list
wp oca-bridge verify ID
wp oca-bridge recover ID
wp oca-bridge audit
wp oca-bridge push ID
wp oca-bridge pull ID
```

Zastąp `ID` identyfikatorem z listy. Na nowym serwerze skonfiguruj prywatny magazyn i dane dostępu, pobierz punkt, sprawdź go i odtwórz. Ustawienia harmonogramu i adres e-mail wersji 0.1.0 są przenoszone, jeśli istnieją. Poprzedni próg liczby archiwów zostaje przeliczony na pełne cykle po siedem przebiegów, z zaokrągleniem w górę. Sprawdź go po aktualizacji.

## English

Install the versioned ZIP via **Plugins → Add Plugin → Upload Plugin** on WordPress 6.9+ and PHP 8.3+ with ZipArchive. Use a single-site POSIX installation. SQL exports require mysqli and prefixed InnoDB tables. WooCommerce enables the commerce modules. The OCA engine and installed profiles provide industry-specific catalogue scope.

Create a private, PHP-owned 0700 directory outside every served web root. Set `OCA_BRIDGE_STORAGE` to its absolute path in your site's configuration. Open **Tools → OCA Backup Bridge** and create a full backup. Run verification, recover into the private directory and compare the results with your source. Select a schedule, full-cycle frequency and retention. Use a host scheduler for low-traffic sites. Enable the separate weekly rehearsal or authenticated off-site mirror if required.

A recovery point reconstructs selected files and an SQL dump under a new private directory. Use an isolated staging site with a matching WordPress version, a fresh empty database and credentials scoped to that database. Import the verified SQL, configure the table prefix and staging URLs, and isolate email, external webhooks and real payments before starting the restored site. Review the catalogue, users, cart and latest orders before deciding on cutover. Files and SQL are captured separately. Pause writes for a coordinated point-in-time recovery. Keep private recoveries, server configuration and remote storage under appropriate access controls.

For a verified import into a dedicated empty staging database, configure the separate restricted account and run `wp oca-bridge restore-db ID`. [Database recovery guide](RESTORE.md). The WP-CLI commands above apply to both languages. Shortcode `[oca_store_tools]` displays native shopping links. The merchant manages taxes, carriers, gateways and publication of help content. [Remote storage guide](TRANSPORT.md) · [Version 0.1.0 recovery](LEGACY.md)
