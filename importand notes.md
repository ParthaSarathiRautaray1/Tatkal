Method	                Purpose	                          Example
make() =	Create a resource for one model	BookingResource::make($booking)
collection() =	Create resources for multiple models	BookingResource::collection($bookings)
resolve() =	Convert a resource into an array	$resource->resolve()
response() =	Convert a resource into an HTTP JSONresponse$resource->response()
additional() = 	Add extra response metadata	$resource->additional([...])
with() =	Define additional response data	Define inside Resource class




rate limit done 

Idempotency starting

