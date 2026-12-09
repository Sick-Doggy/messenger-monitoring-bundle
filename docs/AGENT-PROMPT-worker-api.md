# Prompt dla agenta — projekt #2: API obsługi workerów (monitoring liveness)

Budujemy projekt 2 systemu monitoringu Symfony Messenger (`messenger-monitoring-store`, Symfony 6.4+ / API Platform / PHP 8.2+). Nie znasz poprzedniej sesji — ten dokument jest samodzielny. Serwis ma już (lub będzie miał) ingest cyklu życia **wiadomości** (`POST /api/lifecycles`, kontrakt w `AGENT-PROMPT-store.md`); **Twoim zadaniem jest wyłącznie część „worker"** — rejestracja i liveness procesów konsumentów. Nie ruszaj ingestu wiadomości, współdziel z nim tylko: kanał autoryzacji `X-Api-Key`, konwencję DTO + Provider/Persister (bez kontrolerów), format plain JSON na ingestach, dokładność czasów do mikrosekund.

## Dlaczego ten kontrakt wygląda tak

Biblioteka (`sick-doggy/messenger-monitoring-bundle`, projekt 1) w każdym procesie `messenger:consume <transport>` generuje `workerId` (UUID v4) i raportuje cykl życia procesu: upsert nagłówka przy starcie, znak życia w pętli, ostateczny „stopped" przy czystym SIGTERM. **Crash nic nie wysyła** — jedyną wiarygodną informacją „żyje" jest rytm heartbeatów; dlatego detekcja śmierci liczy się po stronie store'a z nieobecności (staleness), a nie z eventu.

## Kontrakt ingestu (zamknięty — nie zmieniaj kształtu pól)

`X-Api-Key: <token>` wymagany na oba endpointy. Czas RFC3339 z mikrosekundami (RFC3339_EXTENDED).

### 1. `POST /api/workers` — upsert nagłówka po `workerId`

```json
{
  "workerId": "8dcb9340-d021-4c61-a6b7-5d0c2c87d67c",
  "hostname": "consumer-1",
  "pid": 1234,
  "transports": ["task"],
  "queueNames": null,
  "application": "demo-app",
  "environment": "dev",
  "busNames": ["messenger.bus.default"],
  "startedAt": "2026-12-05T10:00:00.123456+01:00",
  "stoppedAt": null
}
```

Semantyka: `workerId` to klucz (id encji). Pierwsze trafienie tworzy rekord (`startedAt` zapamiętany raz); kolejne — idempotentny upsert. `queueNames` i `environment` nullable. `busNames` to lista string — biblioteka wysyła **pełny, rosnący zbiór** busów obserwowanych w procesie; store przepisuje wartość z ostatniego POST-a (unię z istniejącą też jest OK — wybierz i udokumentuj, rekomendacja: przepisywanie, bo nadesłany zbiór jest zawsze supersetem). `stoppedAt` null przy starcie.

### 2. `POST /api/workers/{workerId}/heartbeats` — znak życia

```json
{
  "phase": "running",
  "busNames": ["messenger.bus.default"],
  "occurredAt": "2026-12-05T10:00:05.987654+01:00",
  "isIdle": true,
  "stoppedAt": null
}
```

Semantyka:
- `phase`: `running` (obrót pętli) lub `stopped` (czysty stop przez worker — SIGTERM/`messenger:stop`; wtedy `stoppedAt` zwykle != null).
- Efekt: `lastSeenAt = max(lastSeenAt, occurredAt)` — **nie trzymaj historii heartbeatów** (100 workerów × 30 s ≈ 290k/dobę; `lastSeenAt` + ew. licznik wystarczą; historią liveness zostają tylko `startedAt`/`stoppedAt`). Idempotencja jest darmowa: starszy POST nigdy nie przesunie `lastSeenAt` wstecz.
- `isIdle` (bool) zapisz do UX (widok workera „żyje, ale nic nie robi").
- **`phase: stopped` ustawia `stoppedAt` (jeśli null) i kończy proces w UX — status „stopped", nie licz go do staleness.**

### 3. HTTP 404 na heartbeat ma znaczenie kontraktowe — NIE GO WYŁĄCZAJ

Jeśli `workerId` nie istnieje, `POST /api/workers/{workerId}/heartbeats` **musi zwrócić 404** — biblioteka na 404 robi upsert nagłówka i powtarza heartbeat. Zwracaj 404 JSON-em (np. `{"error":"unknown worker"}`); dopuszcza się też automatyczne utworzenie nagłówka z minimalnymi danymi, ale wtedy bibliotekowy fallback nigdy się nie użyje i stracimy hostname/pid/transports (`heartbeat` ich nie niesie) — **dlatego 404 jest właściwym zachowaniem**.

### 4. Odpowiedzi

Ingest zwraca `201` (utworzony) / `200` (zaktualizowany), błędy walidacji `400`, błędny klucz `401`/`403`. Biblioteka jest failure-safe: traktuje <400 jako sukces, błąd przegrana do warninga — odpowiedź może być minimalna JSON.

## Model danych (encja `Worker`)

| pole | typ | uwagi |
|---|---|---|
| `workerId` | string, id | UUID v4 z biblioteki |
| `hostname` | string | z `gethostname()` |
| `pid` | int | |
| `transports` | JSON string[] | nazwy transportów z komendy consume |
| `queueNames` | JSON string[] / null | |
| `application` | string | indeksuj (filtr) |
| `environment` | string / null | indeksuj |
| `busNames` | JSON string[] | rośnie w miarę konsumpcji |
| `startedAt` | DATETIME(6) | |
| `stoppedAt` | DATETIME(6) / null | ustawiane raz przy `phase: stopped` |
| `lastSeenAt` | DATETIME(6) | aktualizowany na `max()` |

Odczyt (UX): `status` obliczany **przy odczycie**, bez cronów:
- `stopped` gdy `stoppedAt != null`,
- `dead` gdy `stoppedAt == null` **and** `now - lastSeenAt > threshold` (threshold w env, domyślnie np. `3 × interwał heartbeat` ≈ 90 s; interwał wysyła bibliotekę w konfiguracji, store go **nie zna** — stąd stały threshold env; udokumentuj to jaskrawie: interwał po stronie biblioteki = prod 30 s, demo 5 s),
- `running` w przeciwnym razie.

## API Platform: zasoby (szkic)

- **ingest** `POST /api/workers` + `POST /api/workers/{workerId}/heartbeats` — DTO write-only + Persister, plain JSON, `X-Api-Key`. Ścieżka heartbeats musi pasować **dokładnie** (regex: `/api/workers/{uuid}/heartbeats`), bo biblioteka buduje ją `rawurlencode(workerId) + '/heartbeats'`.
- **kolekcja** `GET /api/workers` — filtry `application`, `environment`, `hostname`, `transport` (kontainment w tablicy), `status` (computed, Provider), sort `-lastSeenAt`. Pola pochodne w Providerze: `status`, `secondsSinceLastSeen`.
- **zasób pojedynczy** `GET /api/workers/{workerId}`.

Uwaga na kolidencje ścieżek: ingest `POST /api/workers` i odczyt `GET /api/workers` mogą współdzielić zasób — trzymaj ich semantykę osobno (Persister na write, Provider na read).

## Testy (minimum)

1. upsert idempotentny (2× ten sam POST = 1 rekord),
2. heartbeat na nieznany `workerId` → **404**,
3. `lastSeenAt` nie cofa się (heartbeat ze starszym `occurredAt`),
4. `phase: stopped` ustawia `stoppedAt` i status `stopped`,
5. filtry kolekcji + status computed (running/dead na podstawie „przesuniętego zegara" w teście — nie `sleep`),
6. PHPStan level 8, zero errors.

## Jak wygenerować realne POST-y (użyj ich w testach/kontraktowych)

Projekt 1 ma działające demo wysyłające worker eventy:

```bash
cd demo                      # w repo biblioteki
docker compose up -d mock-store consumer
# mock-store wypisuje każdy POST — skopiuj 1:1 realne payloady do testów
docker compose stop consumer # ostateczny POST phase: stopped
docker compose kill consumer # brak POST-a = przypadek „crash" (staleness)
```

Demo ma `heartbeat_interval: 5`, więc POST-y spływają co 5 s.

## Oczekiwany efekt

Działający ingest workerów (upsert + heartbeats, 404, staleness na odczycie), kolekcja zasobów do UX z filtrowaniem po źródle (`application`/`environment`/`transport`), spec OpenAPI wygenerowana przez API Platform (staję się dokumentacją kontraktu — po powracie do projektu 1). PHP 8.2+, PHPStan level 8 zero errors.
