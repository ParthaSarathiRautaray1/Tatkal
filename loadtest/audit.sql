-- loadtest/audit.sql: run after every rush.
-- Every row returned is a berth sold to more than one confirmed booking.
SELECT bs.seat_id, COUNT(*) AS times_sold
FROM booking_seats bs
JOIN bookings b ON b.id = bs.booking_id
WHERE b.status = 'CONFIRMED'
GROUP BY bs.seat_id
HAVING COUNT(*) > 1;

-- Summary: bookings made vs berths actually taken, for journey 1.
SELECT
  (SELECT COUNT(*) FROM bookings WHERE journey_id = 1 AND status = 'CONFIRMED') AS confirmed_bookings,
  (SELECT COUNT(DISTINCT bs.seat_id)
     FROM booking_seats bs JOIN bookings b ON b.id = bs.booking_id
    WHERE b.journey_id = 1 AND b.status = 'CONFIRMED')                      AS distinct_berths_sold;
