This is how the backend should be divided. 

backend/
  controllers/    receives the request from the browser ("someone clicked login")
  services/       the rules ("is this password correct? is the account approved?")
  repositories/   talks to the database (the only place with SQL)
  config/         database password settings



  rest of readme under frontend > README.md


WP2 - Route pooling (api/routes/, all answer JSON {success, data | error})
  GET  state.php      courier, vehicles, active route (orders, load, ordered stops), available orders
  POST add.php        {"order_ids": [9, 10]}  pool orders: all fit the vehicle TYPE (kg AND m3), or none
  POST remove.php     {"order_id": 10}        take an order out of the planned route
  POST start.php      {}                      start the route (capacity checked again)
  POST complete.php   {"order_id": 9, "pod_type": "Signature" | "Photo", "pod_file": "door.jpg"}
  POST cancel.php     {"order_id": 9}         delivery not possible, order back to the queue
  POST vehicle.php    {"vehicle_id": 2}       change the active vehicle (planned route must still fit)
  Rules: services/RouteService.php   SQL: repositories/RouteRepository.php   DB: database/wp2_routes.sql
  Who: session user_id, or (until login is wired) header X-Demo-User: <username>, like WP3 dispatch.

WP3 - Dispatch queue & proximity allocation (api/dispatch/, all answer JSON {success, ... | error})
  GET  offer.php      my current proposal: {offer_id, order_id, seconds_left, window: 60, distance_km, product, pickup, dropoff, courier_location} or null
  POST accept.php     {"offer_id": 3}   order becomes mine ('Initiated') – one transaction, capacity checked again
  POST decline.php    {"offer_id": 3}   order goes straight to the next-nearest courier with room
  GET  board.php      every open order: Waiting / Offered (courier, seconds_left) / Accepted / On the road
  Every request first expires offers older than 60 s and offers waiting paid orders (no cron on MAMP).
  Nearest = Haversine distance from the courier's last drop-off (view courier_last_dropoff), FEUP depot if none.
  Capacity = vehicle TYPE limits (vehicle_type, from wp2_routes.sql) – the same as WP2.
  WP1 calls DispatchService::dispatch() right after a payment; processQueue() is the safety net.
  Rules: services/DispatchService.php   SQL: repositories/DispatchRepository.php   DB: dispatch_offer (schema.sql)
  Try the SQL by hand: database/wp3_queries.sql
  Who: session user_id, or (until login is wired) header X-Demo-User: <username>. TODO(login).

WP4 - Re-weighting & Return to Origin (api/rto/, all answer JSON {success, data | error})
  POST rto/weigh.php       courier  {"order_id": 13, "measured_kg": 6.5}
                           -> {outcome: "OK"} or {outcome: "RTO", fee: {weight_fee, distance_fee, total_fee, ...}}
                           RTO: order 'RTO Hold', out of the route (courier must not deliver it)
  POST rto/send_back.php   client   {"order_id": 13}   no payment, parcel goes back -> 'Returned'
  POST payments/create.php client   {"order_id": 13, "type": "rto_adjustment"}   pay the fee (WP1 MockGateway)
                           paid -> order 'Initiated' again for the same courier, product weight = real weight
  GET  routes/state.php    + "rto": {on_hold: [...], weighed: [...]}     GET orders/mine.php  + "rto": [...]
  Fee = (MAX(real kg, m3 x 200) - MAX(declared kg, m3 x 200)) x rate_kg + distance origin->destination x rate_km
  Rules: services/RtoService.php   SQL: repositories/RtoRepository.php   DB: database/wp4_reweighing.sql

Admin dashboard - spec §6 Backoffice analytics (api/admin/, JSON {success, stats | error})
  GET  stats.php      orders by status, gains by month (last 6), total gains, average delivery time
                      (accepted -> delivered), RTO incident rate (RTO / weighed orders, WP4), accounts per
                      role and status, approved vehicles by type, document alerts, deliveries of the last 7 days
  Only an active admin. The page (frontend/js/admin.js) only displays the numbers - every count/sum is SQL.
  Rules: services/StatsService.php   SQL: repositories/StatsRepository.php   needs all 5 SQL scripts imported
  Who: session user_id, or (until login is wired) header X-Demo-User: admin. TODO(login).

CSV import / export - spec §6 (api/admin/, admin only, card "CSV import / export" on 4_admin.html)
  GET  export.php?table=users|staff|vehicles|orders     download as .csv (UTF-8; never the password hash;
                                                        text starting with = + - @ gets a ' so Excel runs no formula)
  GET  export.php?table=...&template=1                  empty file with the columns an import needs
  POST import.php   multipart: table, file (.csv, max 1 MB, 200 rows / 50 orders, comma or semicolon)
                    -> {success:true, imported: n}  or  {success:false, error, errors:["Line 4: ...", ...]}
  GET  csv_columns.php                                  required/optional columns per table (shown on the page)
  All or nothing: the whole file is checked and saved in ONE transaction - one wrong row, nothing is saved.
  Same checks as the website forms; passwords are hashed (password_hash); admin accounts cannot be imported;
  orders go through OrderService (server-side price, 'Awaiting Payment'). Columns are matched by name, so an
  export can be imported again (orders: volume_m3 instead of the three sizes is accepted).
  Rules: services/CsvService.php   SQL: repositories/CsvRepository.php   Samples: database/csv_samples/
