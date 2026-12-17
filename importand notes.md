Method	                Purpose	                          Example
make() =	Create a resource for one model	BookingResource::make($booking)
collection() =	Create resources for multiple models	BookingResource::collection($bookings)
resolve() =	Convert a resource into an array	$resource->resolve()
response() =	Convert a resource into an HTTP JSONresponse$resource->response()
additional() = 	Add extra response metadata	$resource->additional([...])
with() =	Define additional response data	Define inside Resource class




1 . rate limit done 

2 . Idempotency starting

First understand the actual problem in Tatkalism
Suppose you are booking a Tatkal ticket.

Your frontend sends:
POST /api/v1/bookings
Authorization: Bearer TOKEN
Content-Type: application/json


Request body:
{
    "journey_id": 101,
    "passengers": [
        {
            "name": "Partha",
            "age": 25
        },
        {
            "name": "Rahul",
            "age": 28
        }
    ]
}


Your Laravel controller receives this request and:
1. Finds available seats.
2. Creates a booking.
3. Generates a PNR.
4. Attaches seats.
5. Saves passengers.
6. Returns a successful response.
Suppose everything succeeds.
First request
Booking created
201 Created

PNR: 1234567890
2 passengers · 2 seats booked

But something goes wrong...
Response lost

Your server successfully created the booking, but the frontend never received the response.

Now what does the frontend know?

It doesn't know whether the booking succeeded or failed.

So it retries the same request.

Your Laravel controller receives it again.

Without idempotency:
First request
Success

PNR: 1234567890

Second request
Success

PNR: 9876543210

Problem
Two bookings for one user intention. Two sets of seats consumed.

This is exactly the problem idempotency solves.
2. What exactly is idempotency?
In simple language:

If you send the same booking request multiple times with the same idempotency key, the server should perform the booking only once.

Think of an idempotency key as a unique receipt number for one booking attempt.

For example:
Idempotency-Key: 7f3c9a1e-1234-4567-8901-abcdef123456


The frontend generates this key before sending the booking request.

The important thing:
- First attempt: use key A.
- Retry: use key A again.
- Another new booking: generate key B.
The key identifies the user's intention, not an individual HTTP request.



