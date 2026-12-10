# Messenger Monitoring — założenia architektoniczne

Dokumentacja założeń wspólnych dla obu projektów (biblioteka + store). Data: 2026-11-16.

## Podział na projekty

Dwa osobne repozytoria, wiązane wyłącznie przez HTTP i kontrakt:

1. **messenger-monitoring** (to repo) — bundle dla deweloperów, Symfony 6.4. Instrumentacja cyklu życia wiadomościMessenger: middleware, stamp korelacyjny, event subscriber, reporter HTTP.
2. **store** (osobny projekt) — aplikacja oparta o **API Platform**: przechowywanie cyklu życia wiadomości + UX do przeglądania. Wystawia HTTP API do zapisu zdarzeń.

Biblioteka nie zależy od API Platform ani od kodu store'a. Kontrakt jest współdzielony przez **spec OpenAPI generowaną przez API Platform** (eksport wersjonowany przy release) — nie przez wspólny package z DTO.

## Koncepcja instrumentacji (biblioteka)

- Monitoring steruje **polityką globalną `policy: expose_all|exclude_all`** (domyślnie `expose_all`) + atrybutami `#[Expose]`/`#[Exclude]` na klasie wiadomości — atrybut zawsze wygrywa z polityką; konflikt obu na jednej klasie = fail-fast (`MonitoringPolicyException`). Atrybuty rozpoznawane tylko na konkretnej klasie (bez rodziców/interfejsów; cache per klasa — `Attribute\InclusionResolver`). Interfejs marker `MonitoredMessage` usunięty (przed v0.1 użytki produkcyjne, brak BC).
- **Decyzja o monitorowaniu zapada raz, u producenta** (`MonitoringMiddleware` pytana przez `InclusionResolver` przy wysyłce); `MonitoringStamp` wozi ją w transporcie — konsumpcja (`MessageLifecycleSubscriber`) działa wyłącznie po stampie, bez re-ewaluacji polityki (zmiana configu nie „obcina" trace'ów w locie).
- Główny mechanizm: **eventy Messenger**. Middleware pełni rolę pomocniczą (nadawanie korelacji).
- **Auto-rejestracja middleware**: bundle przez `RegisterBusMiddlewarePass` (CompilerPass, TYPE_BEFORE_REMOVING — po MessengerPass) wstrzykuje `MonitoringMiddleware` do prefiksu `messenger.bus.*`; deweloper nie konfiguruje middleware. Wyłączenie: `auto_register_bus_middleware: false`. (Tag `messenger.middleware` nie istnieje jako mechanizm w Symfony 6.4 — FrameworkExtension/MessengerPass budują stacky wyłącznie z parametru `$busId.'.middleware'`; dlatego rejestracja jest przez pass, nie przez tag. Stack busa = `IteratorArgument` surowych `Reference`.)
- **Korelacja**: `MonitoringStamp` z `occurrenceId` (UUID) doklejany w `MonitoringMiddleware` przy pierwszym przejściu przez bus (strona producenta). Stamp serializuje się w transporcie, więc producent i konsument raportują to samo wystąpienie. Guard: jeśli stamp istnieje (strona konsumpcji), middleware nie raportuje.
- **Pełny cykl, w tym strona producenta** (decyzja: tak).
- Raportowanie jest failure-safe: błąd POST trafia do loga (debug), nigdy nie psuje aplikacji.

## Cykl życia i etapy (enum `MessageStage`)

Model: wystąpienie → wiele przebiegów (retry) → etaty w przebiegu.

```
sent → received → handled (sukces — koniec życia)
               ↘ failed-retry  (koniec przebiegu, wiadomość wraca do kolejki)
               ↘ failed-final  (koniec życia — failure transport)
```

- `sent` — producent, przekazane do transportu (middleware; jest `SentStamp`)
- `send-failed` — wyjątek przy wysyłce (middleware)
- `received` — worker wyciągnął kopertę (WorkerMessageReceivedEvent)
- `handled` — handler zrealizowany (WorkerMessageHandledEvent) ; dla obsługi synchronicznej raportowane bez `received`
- `failed-retry` — niepowodzenie, nastąpi ponowna próba (WorkerMessageFailedEvent + willRetry)
- `failed-final` — niepowodzenie ostateczne (WorkerMessageFailedEvent + !willRetry)

**Retry = nowy przebieg tego samego schematu** (received → handled/failed ...). Numer przebiegu nie przenosimy — pochodna sekwencji zdarzeń.

## Model danych store'a

Nagłówek wpisu + kolekcja stanów z datami:

```
MonitoredMessage (nagłówek)
 ├─ id             = occurrenceId (korelacyjny z biblioteki)
 ├─ className
 ├─ monitoringId   = identyfikator biznesowy od dewelopera (nullable, indeks;filtr główny w UX)
 ├─ name           = własna nazwa wystąpienia (nullable; wyświetlana w UX zamiast className)
 ├─ processId      = identyfikator procesu (sprawy; nullable; grupuje WIELE wystąpień/message'ów)
 ├─ tags[]         = etykiety dewelopera (kolekcja; do filtrowania w UX)
 ├─ application    = aplikacja-producent (origin; wyliczany przez store z pierwszego wpisu `sent`, indeksowany)
 └─ statuses[]     (kolekcja; ten sam stage może wystąpić wielokrotnie — retry)
      { stage, occurredAt, application?, environment?, busName?, transportName?, handlerName?, errorClass?, errorMessage? }
```

**Multi-aplikacyjność**: `application` jest przy **każdym stanie**, nie tylko w nagłówku — wystąpienie wysłane przez aplikację A i obsłużone przez B raportują tę samą kolekcję (store scala), a każdy stan wie, kto go raportował. Nagłówek trzyma `application` jako origin-producenta (indeks, filtr w UX). `environment` (opcjonalne) rozdziela prod/staging/dev.

Cykle nie są osobną encją — kolejne przebiegi wynikają z powtórzeń etapów; UX składa sekwencję po `occurredAt`. **`occurredAt` to RFC3339 z mikrosekundami (RFC3339_EXTENDED)** — stany mieszczące się w tej samej sekundzie muszą mieć rozróżniowalne czasy.

**monitoringId (id biznesowe)**: deweloper deklaruje go na klasie wiadomości atrybutem `#[MonitoringId('nazwa')]` — nazwa jest rozwiązywana jako publiczna metoda (priorytet) lub publiczne property; błędna konfiguracja atrybutu → `null` (fail-safe). Korelacja: `occurrenceId` = tożsamość techniczna wystąpienia, `monitoringId` = referencja biznesowa do wyszukiwania (może się powtarzać między wystąpieniami).

**processId (sprawy)**: proces to wiadomość grupująca wiele wystąpień (i wiele klas message). Źródła: jawny `ProcessIdStamp` > ambient (handler obsługiwany w kontekście procesu — worker enter/exit symetryczny) > atrybut `#[ProcessId]` na klasie. Propagacja przez transport tak jak MonitoringStamp; między aplikacjami po HTTP: nagłówek `Process-Id` (realizacja przez `HttpProcessIdSubscriber`). Store: pole nagłówka (`monitored_message.process_id`, index); przyszły UX grupuje sprawy.

**name i tags**: kolejne deklaratywne rozwiązania w `SickDoggy\MessengerMonitoring\Attribute\` (para atrybut+resolver): `#[Name('...')]` — własna nazwa wystąpienia (UX zamiast className), `#[Tags([...])]` — etykiety do filtrowania. Wszystkie trzy wartości składane są przez `MessageContextFactory` do `MessageContext` (className + monitoringId + name + tags) i przechodzą w nagłówku każdego POST-u. Store: `monitoring_id`, `name` (nullable, indeksowane), `tags` (kolekcja) — upsert: pierwsze niepuste trafienie, null/pusta lista nie nadpisuje.

**payload (opcjonalne, atrybut #[Payload(groups?: [...])])**: deweloper wyraża zgodę na przesłanie
zserializowanego message'a (Symfony Serializer → JSON string). Payload jest **przypisany do stanów wytworzonych
na stronie producenta** (sent/handled synchroniczna/send-failed) — pole `status_entry.payload` (TEXT/JSON, nullable).
Wymagania po stronie aplikacji: `symfony/serializer` + `symfony/property-access` i `framework: serializer: { enabled: true }`;
Brak serializera przy użyciu atrybutu → twarde `PayloadAttributeException` (błąd konfiguracji, fail-fast;
developer ma go wykryć w testach) — decyzja użytkownika 2026-11-17. Błąd normalizacji konkretnego payloadu →
failure-safe (log + null). Serializacja honoruje normalizers aplikacji i grupy.
## Kontrakt HTTP (ingest)

Kontrakt realizuje spec OpenAPI generowana przez API Platform (eksport wersjonowany przy release; **v3**, 2026-11-20). Ingest = dwa endpointy (zasoby `Monitor` + `MonitorState` zagnieżdżony):

- `POST /api/monitors` — upsert nagłówka wystąpienia po `occurrenceId` (ciało: `occurrenceId`, `className`, `monitoringId?`, `processId?`, `name?`, `tags[]`).
- `POST /api/monitors/{occurrenceId}/states` — idempotentne dopisanie stanu (ciało: `stage`, `occurredAt`, `application`, `environment?`, `busName?`, `transportName?`, `handlerName?`, `errorClass?`, `errorMessage?`).

Biblioteka wysyła **POST stanu przy każdej zmianie statusu** (`StatusChangePublisher` → `StoreLifecycleReporter`) — dzięki temu każdy stan dolatuje w czasie rzeczywistym, a buforowanie nie jest potrzebne (crash procesu nie traci danych). Przepływ: najpierw POST stanu; **HTTP 404 → upsert nagłówka → ponowny POST stanu**. Steady-state konsumenta = 1 wywołanie na stan; jednocześnie nagłówek zgłasza się od producenta przy pierwszym stanie i samo-leczy przypadki zgubionego nagłówka. Nieatomiczność (nagłówek dolatł, stan nie) goi się sama — kolejny stan znów trafia w fallback, upsert jest idempotentny.

```json
{
  "stage": "sent",
  "occurredAt": "2026-11-16T21:29:50.123+01:00",
  "application": "billing",
  "environment": "prod",
  "busName": "messenger.bus.default",
  "transportName": null,
  "handlerName": null,
  "errorClass": null,
  "errorMessage": null
}
```

- **Idempotencja**: klucz duplikatu = (occurrenceId + stage + occurredAt + application). Ponowny POST stanu → zwrot istniejącego wpisu z tym samym `id`, nie podwojony wpis.
- Dopisanie stanu dla nieistniejącego nagłówka → HTTP 404 (fallback biblioteki opiera się na tym zachowaniu — potwierdzone do zespołu API).
- Format: zwykły JSON (`application/json`), nie JSON-LD, dla endpointów ingestu.
- Uwierzytelnianie: nagłówek `X-Api-Key` — **wymagany do wszystkich operacji** (decyzja 2026-11-20); `api_key` w bibliotece obowiązkowy (fail-fast w konfiguracji).
- Odczyt (UX): kolekcja nagłówków `/api/monitors` z filtrami `monitoringId`/`processId`/`tags` (AND); historia stanów `/api/monitors/{occurrenceId}/states` chronologicznie, filtry `stage` (OR) i `application`.
- Zgłoszone zespołowi API (braki spec v3 względem modelu danych): pole `application` jako origin-producenta w nagłówku Monitora, pole `payload` na MonitorState, sprecyzowanie kodu odpowiedzi duplikatu (200/201).

## Zasoby / kolekcje po stronie store (do przeglądu przy projektowaniu)

- Kolekcja nagłówków `MonitoredMessage` (przegląd wiadomości w UX).
- Zasób nagłówka `MonitoredMessage` z sub-kolekcją `statuses` (podgląd pełnego cyklu; UX sortuje po `occurredAt`).
- Zasoby projektowane jako DTO + Provider/Persister, dokumentacja przez Swagger/OpenAPI z API Platform.

## Poza zakresem biblioteki (celowo)

Metryki transportowe: głębokość kolejek, czas oczekiwania w kolejce, agregaty. Monitoring dotyczy cyklu życia pojedynczych wiadomości.

## Szkic kontraktu Worker (monitorowanie workerów — demo, docelowo projekt #2)

Zasób **obok** `Monitor` (worker nie jest wiadomością, piggyback zanieczyszcza agregat). Opt-in w bibliotece
(`worker: { enabled: bool, heartbeat_interval: int }` — worker nie ma markera, flaga globalna). Statusy:

- `POST /api/workers` — upsert nagłówka po `workerId` (UUID generowany przez bibliotekę przy starcie procesu):
  ciało `workerId`, `hostname`, `pid`, `transports[]`, `queueNames[]`, `application`, `environment?`,
  `busNames[]`, `startedAt`, `stoppedAt?`. `busNames` rośnie w miarę konsumpcji (Symfony nie podaje busów
  w WorkerMetadata — zbiór zbierany z `BusNameStamp` na `WorkerMessageReceivedEvent`).
- `POST /api/workers/{workerId}/heartbeats` — znak życia: ciało `phase` (`running`/`stopped`),
  `busNames[]` (rośnie w miarę konsumpcji), `occurredAt`, `isIdle`, `stoppedAt?`. Tożsamość procesu
  (application/environment/transports/queueNames) jest tylko w nagłówku — jest stała przez życie
  procesu, heartbeat niesie wyłącznie to, co dynamiczne. HTTP 404 → fallback: upsert nagłówka
  → powtórny heartbeat (symetria z monitorami).

**Heartbeat jest fundamentem** — crash (SIGKILL/OOM) nic nie wysyła; detekcja = staleness po stronie store'a
przy odczycie (`stopped = null` i `now - lastSeenAt > N × interwał` → dead; bez crona, `lastSeenAt = max(...)`).
Heartbeatów NIE trzymać historycznie (100 workerów × 30 s ≈ 290k/dobę) — tylko `lastSeenAt`; historią zostają
eventy `started`/`stopped`. `WorkerStoppedEvent` = czysty stop (SIGTERM/`messenger:stop`); Symfony 6.4 nie
niesie exit code — pomijamy. Powiązanie: docelowo `workerId` na `MonitorState` (atrybucja stanów do procesu).

## Konfiguracja biblioteki

```yaml
messenger_monitoring:
    application: '%env(MONITORING_APP_NAME)%'     # wymagane: nazwa aplikacji raportującej
    endpoint: '%env(MONITORING_ENDPOINT_URL)%'    # wymagane: BASE URL store'a (doklejane /api/monitors)
    api_key: '%env(MONITORING_API_KEY)%'          # wymagane: X-Api-Key
    environment: '%env(MONITORING_ENVIRONMENT)%'  # opcjonalne: prod/staging/dev
    timeout: '2.0'                                # opcjonalny, sekundy
```
