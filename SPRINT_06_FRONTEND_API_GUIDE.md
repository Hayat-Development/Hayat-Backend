# Sprint 6 Frontend API Guide (`sprint-6-backend`)

## Base URL & Auth
- Base path: `/api/v1`
- Auth: `Authorization: Bearer <token>`

## Key Endpoints & Aliases
- **Voluntary Requests (Donor):**
  - `GET /api/v1/donor/voluntary-requests`
  - `POST /api/v1/donor/voluntary-requests`
  - `GET /api/v1/donor/voluntary-requests/active`
  - `GET /api/v1/donor/voluntary-requests/{voluntaryRequest}`
  - `POST /api/v1/donor/voluntary-requests/{voluntaryRequest}/cancel`
  - `POST /api/v1/donor/voluntary-requests/{voluntaryRequest}/appointment/reply`
  - **Alias (Backward Compatibility):** `POST /api/v1/donor/voluntary-requests/{voluntaryRequest}/appointment/respond`
- **Voluntary Requests (Bank):**
  - `GET /api/v1/bank/voluntary-requests`
  - `POST /api/v1/bank/voluntary-requests/{voluntaryRequest}/decline`
  - `POST /api/v1/bank/voluntary-requests/{voluntaryRequest}/complete`
- **Blood Type Verification:**
  - `POST /api/v1/blood-type-verifications` (Requires `UserRole::BloodBankRep->value` = `'bank_rep'`)

## Response Shapes
- Standard resource/collection responses use `data` (and `meta` / `links` when paginated).
- Blood type verification returns:
  - `201 Created`: `{ "data": { ... }, "idempotent": false }`
  - `200 OK` (duplicate `reference` for same bank + donor): `{ "data": { ... }, "idempotent": true }`

## Error Codes
- `401`: Unauthenticated.
- `403`: Forbidden (e.g. `STAFF` / `bank_staff` calling blood type verification, or account not linked to a bank).
- `404`: Not found / outside ownership.
- `409`: Conflict (stale `expected_version`, active commitment, or cooldown).
- `422`: Validation error (e.g. `reason` min 5 chars, `exam_confirmed` required).