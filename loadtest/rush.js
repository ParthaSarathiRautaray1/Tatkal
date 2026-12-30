// loadtest/rush.js: the 10:00 Tatkal rush against POST /api/v1/bookings
//
// Run A (single worker):   php artisan serve            then:  k6 run loadtest/rush.js
// Run B (parallel server): k6 run -e BASE=http://<parallel-server> loadtest/rush.js
//
// Each virtual user pretends to be a different seeded user via the dev-only
// X-Test-User header (step 01.5), so no tokens are needed. Works only with APP_ENV=local.
//
// POST /bookings is rate limited per user (step 02.5, default 10/min). Random users
// average ~6 requests a minute here, so a few get 429. To measure only the seat race,
// start the server with TATKAL_BOOKING_RATE_LIMIT=0 in .env (then php artisan config:clear).
//
// POST /bookings needs an Idempotency-Key header (step 02.7). Every iteration here is
// a NEW booking attempt, so each one sends a new key (VU number + iteration number).
import http from 'k6/http';
import { check } from 'k6';

export const options = {
  scenarios: {
    tatkal_rush: {
      executor: 'ramping-arrival-rate',
      startRate: 0,
      timeUnit: '1s',
      preAllocatedVUs: 500,
      maxVUs: 3000,
      stages: [
        { target: 500, duration: '10s' }, // the 10:00:00 spike
        { target: 500, duration: '50s' }, // sustained rush
        { target: 0, duration: '10s' },
      ],
    },
  },
  thresholds: {
    http_req_duration: ['p(95)<1000'],
    http_req_failed: ['rate<0.01'],
  },
};

const BASE = __ENV.BASE || 'http://127.0.0.1:8000';
const JOURNEY_ID = Number(__ENV.JOURNEY || 1); // journey 1 = the hot train
const USERS = 5000;                            // users seeded by TatkalSeeder

// 409 "sold out", 429 "slow down" and 503 "busy, try again" are correct answers, not failures.
http.setResponseCallback(http.expectedStatuses(201, 409, 429, 503));

export default function () {
  const userId = Math.floor(Math.random() * USERS) + 1;

  const body = JSON.stringify({
    journey_id: JOURNEY_ID,
    passengers: [{ name: `P${userId}`, age: 30 }],
  });

  const res = http.post(`${BASE}/api/v1/bookings`, body, {
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      'X-Test-User': String(userId),
      'Idempotency-Key': `rush-${Date.now()}-${__VU}-${__ITER}`,
    },
    timeout: '10s', // a user who waits 10 s has given up
  });

  check(res, {
    'booked (201)': (r) => r.status === 201,
    'sold out (409)': (r) => r.status === 409,
    'rate limited (429)': (r) => r.status === 429,
    'busy (503)': (r) => r.status === 503,
    'answered (201, 409, 429 or 503)': (r) => [201, 409, 429, 503].includes(r.status),
  });
}
