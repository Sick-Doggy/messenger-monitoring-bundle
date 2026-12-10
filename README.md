# messenger-monitoring

Bundle Symfony 6.4 monitorujący cykl życia wiadomości Symfony Messenger.

## Jak to działa

Monitoring wiadomości steruje **polityką + atrybutami** (interfejs marker został usunięty):

```yaml
messenger_monitoring:
    policy: 'expose_all'   # expose_all — wszystkie wiadomości domyślnie monitorowane
                           # exclude_all — żadna domyślnie (tylko #[Expose])
```

Atrybut na klasie wiadomości zawsze wygrywa z polityką:

```php
use SickDoggy\MessengerMonitoring\Attribute\Exclude;

#[Exclude]                    // wyłączona z monitorowania niezależnie od polityki
final class InternalPing { }

// (bez atrybutu: monitorowana przy expose_all, pominięta przy exclude_all)
```

Konflikt `#[Expose]` + `#[Exclude]` na jednej klasie = błąd konfiguracji (fail-fast).
Decyzja zapada raz u producenta (stamp `MonitoringStamp` leci w transporcie) — konsumpcja
raportuje każde wystąpienie ze stempelkiem, nawet gdyby lokalna konfiguracja się zmieniła.

Bundle nasłuchuje eventów Messengera i raportuje cykl życia po HTTP do serwisu store (API Platform):

`sent` → `received` → `handled` | `failed-retry` | `failed-final`

Identyfikacja egzemplarza wiadomości: middleware w stacku busa dokleja `MonitoringStamp`
z korelacyjnym UUID (`occurrenceId`), który serializuje się razem z wiadomością w transporcie —
dzięki temu producent i konsument raportują jedno wystąpienie.

**Model raportowania**: przy każdej zmianie statusu biblioteka wysyła POST
(`StatusChangePublisher`) — nagłówek (`occurrenceId`, `className`) + kolekcja `statuses`
z jednym nowym wpisem. Store scala stany po `occurrenceId` (duplikaty po
`occurrenceId + stage + occurredAt + application` są ignorowane).

## Instalacja

```bash
composer require sick-doggy/messenger-monitoring-bundle
```

## Konfiguracja

Przykładowa konfiguracja z **wszystkimi polami** (minimalna to tylko `application`, `endpoint`, `api_key`):

```yaml
# config/packages/messenger_monitoring.yaml
messenger_monitoring:
    policy: 'expose_all'                          # expose_all | exclude_all (domyślnie expose_all);
                                                  # #[Expose]/#[Exclude] na klasie wygrywają z polityką
    application: '%env(MONITORING_APP_NAME)%'     # wymagane: nazwa Twojej aplikacji (trafia do każdego stanu)
    endpoint: 'https://store.example.com'         # wymagane: base URL store'a (klient dokleja /api/monitors, /api/workers)
    environment: 'prod'                           # opcjonalne: etykieta środowiska prod/staging/dev (domyślnie null)
    api_key: '%env(MONITORING_API_KEY)%'          # wymagane: nagłówek X-Api-Key do store'a
    timeout: 2.0                                  # opcjonalne: HTTP timeout w sekundach (domyślnie 2.0)
    auto_register_bus_middleware: true            # opcjonalne: auto-wstrzyknięcie MonitoringMiddleware (domyślnie true;
                                                  #           false = rejestracja ręczna w messenger.yaml)
    process_header_name: 'Process-Id'             # opcjonalne: nagłówek HTTP, z którego czytany jest processId
    worker:                                       # opcjonalny monitoring workerów (domyślnie wyłączone)
        enabled: true                             # włącza upsert + heartbeats procesów messenger:consume
        heartbeat_interval: 30                    # minimalny odstęp heartbeatów w sekundach (domyślnie 30)
```

Nazwa aplikacji trafia do **każdego stanu** w kolekcji (`application` + opcjonalne `environment`),
dzięki czemu wystąpienie wysłane przez jedną aplikację i obsłużone przez inną
raportuje się z obu perspektyw.

Nazwa aplikacji trafia do **każdego stanu** w kolekcji (`application` + opcjonalne `environment`),
dzięki czemu wystąpienie wysłane przez jedną aplikację i obsłużone przez inną
raportuje się z obu perspektyw.

## Rejestracja middleware (automatyczna)

NIE musisz nic dodawać do `messenger.yaml` — bundle sam wstrzykuje
`MonitoringMiddleware` do wszystkich busów (`messenger.bus.*`) przez CompilerPass.

Wyłączenie automatycznej rejestracji (i rejestracja ręczna w `messenger.yaml`):

```yaml
messenger_monitoring:
    auto_register_bus_middleware: false
    # framework:
    #     messenger:
    #         buses:
    #             messenger.bus.default:
    #                 middleware:
    #                     - SickDoggy\MessengerMonitoring\Middleware\MonitoringMiddleware
```

## Deklaratywne atrybuty (SickDoggy\MessengerMonitoring\Attribute\)

Na klasie wiadomości możesz użyć atrybutów (każde rozwiązanie = para: atrybut + resolver w `Attribute\`):

| Atrybut | Co robi | Przykład |
|---|---|---|
| `Expose` | monitoruj tę wiadomość niezależnie od polityki (ma sens przy `exclude_all`) | `#[Expose]` |
| `Exclude` | wyłącz z monitorowania niezależnie od polityki (ma sens przy `expose_all`) | `#[Exclude]` |
| `MonitoringId` | id biznesowe wystąpienia — nazwa **publicznego property lub metody** (metoda ma priorytet) | `#[MonitoringId('invoiceId')]` |
| `Name` | własna nazwa wystąpienia (w store/UX zamiast nazwy klasy) | `#[Name('Wystawienie faktury')]` |
| `Tags` | etykiety do filtrowania | `#[Tags(['billing', 'critical'])]` |
| `Payload` | zgoda na serializację message do store (Symfony Serializer; payload tylko na stanach producenta) | `#[Payload(groups: ['monitoring'])]` |
| `ProcessId` | identyfikator procesu (sprawy) — grupujący wiele message'ów | `#[ProcessId('orderId')]` |

Payload wymaga `composer require symfony/serializer symfony/property-access` i `framework: serializer: { enabled: true }`. Atrybut przy braku serializera rzuca `PayloadAttributeException` (fail-fast — do wyłapania w testach); błąd normalizacji konkretnego payloadu jest failure-safe (log + null).

```php
use SickDoggy\MessengerMonitoring\Attribute\MonitoringId;
use SickDoggy\MessengerMonitoring\Attribute\Name;
use SickDoggy\MessengerMonitoring\Attribute\Tags;

#[MonitoringId('invoiceId')]
#[Name('Wystawienie faktury')]
#[Tags(['billing', 'critical'])]
final class SendInvoice { ... }
```

Wszystkie deklaratywne "rozwiązania" żyją w namespace `SickDoggy\MessengerMonitoring\Attribute\`,
każde jako para: atrybut + resolver.

Wartości trafiają do nagłówka payloadu (`monitoringId`, `name`, `tags`) i na nagłówek
w store z upsert-semantyką (pierwsze niepuste trafienie; null/pusta lista nie nadpisuje).

## Jak działa payload (mutowalny message, retry)

Payload jest snapshotem **stanu obiektu w chwili danego stanu**. Handler może mutować wiadomość —
przykład w demie (`demo:process` + mutowalna `ProcessInvoice`):

| Moment | Co widzi serializator | Może się różnić? |
|---|---|---|
| `sent` (producent, dispatch) | stan wejścia do transportu ("na szynie") | baza odniesienia |
| `received` (konsument, inny proces) | stan po deserializacji = wersja `sent` | nie (round-trip) |
| `handled`/`failed` (konsument) | stan **po** wykonaniu handlera / w momencie wyjątku | **tak** — handler mógł mutować |
| przebieg 2 (retry) | retry wysyła kopertę **z mutacją z poprzedniej próby** | **tak** |

Dwie uwagi: (1) payload raportujemy tylko na stanach producenta, więc w store widzisz zawsze
oryginalną treść wysłaną — mutacje handlera nie wchodzą do payloadów; (2) re-wysyłka retry
omija middleware busa (idzie wprost do transportu), więc nie generuje nowego stanu `sent` —
zmutowaną wersję kolejki zobaczysz dopiero jako `received` kolejnego przebiegu.

Dobra praktyka: `monitoringId` (i atrybuty deklaratywne) trzymaj w niemutowalnych polach,
żeby korelacja nie "dryfowała" między przebiegami.

## Propagacja procesu (processId)

Jedno wystąpienie sprawy (np. sprawa z systemów biznesowych) może obejmować wiele
message'ów — w tym wiadomości wysyłane **podczas handlerów** ("1 message zakłada sprawę,
drugi przesyła pliki"). Źródła processId (priorytet):

1. jawny stamp na dispatchu: `$bus->dispatch($msg, [new ProcessIdStamp('SPR-1')])`,
2. ambient: gdy handler (consumer) jest obsługiwany właśnie dla message z procesem,
   nowe dispatchowane message automatycznie go dziedziczą,
3. atrybut `#[ProcessId('orderId')]` — klasa wywóluje proces własną wartością (metoda lub publiczne property),
4. HTTP brzeg: nagłówek `Process-Id` (`HttpProcessIdSubscriber` na `kernel.request`; czyści się na `kernel.finish_request`).

`processId` trafia do nagłówka każdego POST-a; store grupuje wystąpienia po nim (widok sprawy).
Worker czyści ambient symetrycznie (try/finally) — kolejne wiadomości bez stampu nie dziedziczą go.

## Jakość kodu (wymagane)

Analiza statyczna **PHPStan poziom 8 jest wymagana** — kod przechodzi z **zerem błędów**,
bez wpisów `ignoreErrors` (ignory to dług, nie naprawa). Każda zmiana w `src/` musi
przejść analizę przed merge'em:

```bash
composer install
composer phpstan        # phpstan analyse, konfiguracja: phpstan.neon (level 8, phpVersion 8.2)
```

## Zasady

- Raportowanie nigdy nie psuje aplikacji: nieudany POST jest logowany (debug) i pomijany.
- Monitorowane są wiadomości przesyłane asynchronicznie; obsługa synchroniczna raportowana jako etap `handled` bez `received`.

## Kontrakt API

Kształt payloadu (`JsonPayload`) ma odzwierciedlać spec OpenAPI generowaną przez serwisy store (API Platform).
Kontrakt jest współdzielony przez spec, nie przez wspólny kod.
