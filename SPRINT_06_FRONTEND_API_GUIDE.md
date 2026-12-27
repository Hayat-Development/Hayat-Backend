# Sprint 6 — Backend API

Render after deployment: https://hayat-backend-lh8k.onrender.com/api/v1
Use Accept: application/json and Authorization: Bearer <token>. Paths below are relative.
Run php artisan migrate on deployment. The new migration preserves history on deletion and
enforces one pending or accepted voluntary request per donor. Resolve any pre-existing
duplicate active rows before migration. Rollback retains non-cascading history keys.

## Voluntary requests

- GET /lookups/blood-banks — use the existing lookup. Select an active bank in the donor's city.
- POST /donor/voluntary-requests — {"bank_id":12,"kind":"blood_type_check","notes":"Morning preferred"}
  Kind can also be donation. Send wants_to_donate: true with blood_type_check if the donor wants both. This records intent and does not log a donation. Notes optional, up to 400 characters. Unknown blood type requires
  a check. The 90-day wait applies to donation only. Never change visibility or availability.
- GET /donor/voluntary-requests and GET /donor/voluntary-requests/{id}
- GET /donor/voluntary-requests/active — data is null when inactive. Also check GET /donor/active-commitment for campaigns.
- POST /donor/voluntary-requests/{id}/cancel — {"expected_version":1,"reason":"Unavailable"} (reason optional, 5–400 characters).
- GET /bank/voluntary-requests — optional q (name or phone), kind, status, sort (latest or oldest), page.
- GET /bank/voluntary-requests/{id} — donor summary restricted to this bank.
- POST /bank/voluntary-requests/{id}/decline — pending only, expected_version and mandatory reason (5–400).

Creation returns 201. Example response excerpt:
~~~json
{"data":{"id":21,"kind":"blood_type_check","status":"pending","version":1,"bank":{"id":12,"name":"بنك الدم","city":"غزة","area":"الرمال"},"appointment":null,"can_cancel":true,"can_reply_appointment":false}}
~~~
Lists return data[] and meta with page, last_page, per_page, total.
Statuses: pending, accepted, declined, cancelled, completed. Acceptance means the bank proposed
a time. Check appointment.status for donor confirmation.

## Scheduling

- POST /bank/voluntary-requests/{id}/appointment
- PUT /donor/voluntary-requests/{id}/appointment/reply
- POST /bank/requests/{id}/responses/{responseId}/appointment
- PUT /donor/requests/{id}/appointment/reply

Bank staff and reps propose a future time with an explicit UTC offset.
~~~json
{"expected_version":1,"scheduled_at":"2027-01-12T11:00:00+02:00"}
~~~
Donor replies with {"expected_version":2,"status":"accepted"} or
{"expected_version":2,"status":"change_requested","requested_at":"2027-01-13T12:00:00+02:00"}.
A different future time requires a new proposal from the bank. Display returned UTC times in Asia/Gaza.
For voluntary requests use data.request.version after a mutation. For active accepted campaign responses
start at expected_version 0, then use appointment.appointment_version. Read appointment, can_schedule
and can_reply_appointment on the response (my_response for donors). Example campaign response excerpt:
~~~json
{"data":{"response_id":9,"appointment_version":1,"appointment":{"status":"proposed","appointment_version":1,"scheduled_at":"2027-01-12T09:00:00.000000Z"}}}
~~~

## Lab results (bank_rep only)

- POST /bank/voluntary-requests/{id}/blood-type-result — accepted request and confirmed appointment.
  Never send donor_id. Example for a first result:
~~~json
{"blood_type":"O+","submission_key":"8c721ae7-352a-445c-9e95-a343b40165ac","exam_confirmed":true,"reason":null,"expected_version":3}
~~~
- POST /bank/donors/{id}/blood-type-results — independent exam. Replace expected_version with
  profile_version from GET /bank/donors. Only visible donors in the bank's city qualify.
- The server returns a reference formatted as LAB-#####. Reuse the same submission_key when retrying. Any change to an existing type requires a reason of 5–400 characters.
  On retry send the same payload. First save returns 201 with data and idempotent false.
  An identical retry returns 200 and idempotent true. Refresh the profile and active request.
  To confirm donation history in the same save, send history_status as recorded or never_donated.
  For recorded, include last_donation_date in YYYY-MM-DD. Leave both fields out to keep the existing history.
  A check completes automatically. Donation remains open. No separate /complete action.
  Keep PATCH /bank/donors/{id}/donation-history for existing history operations.

## In-app notifications and errors

GET /donor/notifications or /bank/notifications. Use meta.unread_count and the existing
PATCH .../notifications/{id}/read or .../notifications/read-all. Open voluntary_request_id first,
otherwise request_id with optional response_id, otherwise the donor profile.

401 sign in again. 403 role or inactive account/bank. 404 outside scope or missing.
409 returns code and message. Refresh details for STALE_APPOINTMENT, STALE_VOLUNTARY_REQUEST,
STALE_PROFILE or REQUEST_CLOSED. Show the current commitment for ACTIVE_COMMITMENT.
Explain DONATION_WAITING_PERIOD or REFERENCE_CONFLICT. For 422 render errors[field] beside the input.
