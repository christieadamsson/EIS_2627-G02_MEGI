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
  Rules: services/RouteService.php   SQL: repositories/RouteRepository.php   DB: database/cms_database.sql, Part 3
  Who: the logged-in courier (PHP session, api/_session.php).

WP3 - Dispatch queue & proximity allocation (api/dispatch/, all answer JSON {success, ... | error})
  GET  offer.php      my current proposal: {offer_id, order_id, seconds_left, window: 60, distance_km, product, pickup, dropoff, courier_location} or null
  POST accept.php     {"offer_id": 3}   order becomes mine ('Initiated') – one transaction, capacity checked again
  POST decline.php    {"offer_id": 3}   order goes straight to the next-nearest courier with room
  GET  board.php      every open order: Waiting / Offered (courier, seconds_left) / Accepted / On the road
  Every request first expires offers older than 60 s and offers waiting paid orders (no cron on MAMP).
  Nearest = Haversine distance from the courier's last drop-off (view courier_last_dropoff), FEUP depot if none.
  Capacity = vehicle TYPE limits (vehicle_type, from cms_database.sql Part 3) – the same as WP2.
  WP1 calls DispatchService::dispatch() right after a payment; processQueue() is the safety net.
  Rules: services/DispatchService.php   SQL: repositories/DispatchRepository.php   DB: dispatch_offer (cms_database.sql Part 1)
  Try the SQL by hand: database/wp3_queries.sql
  Who: the logged-in courier (PHP session, api/_session.php).

WP4 - Re-weighting & Return to Origin (api/rto/, all answer JSON {success, data | error})
  POST rto/weigh.php       courier  {"order_id": 13, "measured_kg": 6.5}
                           -> {outcome: "OK"} or {outcome: "RTO", fee: {weight_fee, distance_fee, total_fee, ...}}
                           RTO: order 'RTO Hold', out of the route (courier must not deliver it)
  POST rto/send_back.php   client   {"order_id": 13}   no payment, parcel goes back -> 'Returned'
  POST payments/create.php client   {"order_id": 13, "type": "rto_adjustment"}   pay the fee (WP1 MockGateway)
                           paid -> order 'Initiated' again for the same courier, product weight = real weight
  GET  routes/state.php    + "rto": {on_hold: [...], weighed: [...]}     GET orders/mine.php  + "rto": [...]
  Fee = (MAX(real kg, m3 x 200) - MAX(declared kg, m3 x 200)) x rate_kg + distance origin->destination x rate_km
  Rules: services/RtoService.php   SQL: repositories/RtoRepository.php   DB: database/cms_database.sql, Part 5

Admin dashboard - spec §6 Backoffice analytics (api/admin/, JSON {success, stats | error})
  GET  stats.php      orders by status, gains by month (last 6), total gains, average delivery time
                      (accepted -> delivered), RTO incident rate (RTO / weighed orders, WP4), accounts per
                      role and status, approved vehicles by type, document alerts, deliveries of the last 7 days
  Only an active admin. The page (frontend/js/admin.js) only displays the numbers - every count/sum is SQL.
  Rules: services/StatsService.php   SQL: repositories/StatsRepository.php   needs all 5 SQL scripts imported
  Who: the logged-in admin (PHP session, api/_session.php).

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

Login & security - spec §3 (api/auth/, JSON {success, user | error[, field]})
  POST login.php      {"email", "password"}   password_verify() against the password_hash() in user.password_hash;
                      new session id after login; pending / disabled accounts cannot log in
  POST register.php   {"name","username","email","phone","nif","citizen_card","role","password"}
                      client = active at once, courier / staff = pending (approved on 5_staff / 4_admin)
  POST logout.php     GET me.php (the logged-in user, or 401)
  Session: $_SESSION['user_id'] and ['role']. Rules: services/AuthService.php  SQL: repositories/UserRepository.php
  The pages keep a copy {name, username, role} in localStorage; data.js checks it against me.php on every page.

Accounts, vehicles, My account (api/accounts/, api/vehicles/, api/profile/ - session only)
  GET  accounts/list.php?role=staff|courier|client     admin: staff | staff: couriers, clients, proposed staff
  POST accounts/action.php    {"user_id", "action": approve|reject|disable|enable|remove}
  POST accounts/update.php    {"user_id", "name","email","phone","nif","citizen_card"}   (username: only its owner)
  POST accounts/create_staff.php  admin: new staff is active | staff: proposed, pending until an admin approves
  GET  vehicles/list.php      POST vehicles/review.php {"vehicle_id", "action": approve|reject}   staff only
  POST vehicles/register.php  courier: {"plate","model","type": Bike|Moto|Van|Truck,"insurance","inspection","certificate"}
  POST vehicles/renew.php     courier, own vehicle: {"vehicle_id","insurance","inspection","certificate"}
         New and renewed vehicles are 'Pending' until staff approves them. Capacity comes from the vehicle type (WP2).
         Dates: today or later. Only the certificate's file name is stored (upload simulated, like the e-POD photo).
         Renewing is refused while the vehicle is on a started route.
  GET  profile/me.php         POST profile/update.php      POST profile/password.php {"current","next"}
  Rules: "remove" only for accounts WITHOUT history (orders, deliveries, approvals) - otherwise disable.
         A courier with unfinished orders cannot be disabled / removed. Nobody manages their own account here.
  Rules: services/AccountService.php, VehicleService.php   SQL: UserRepository.php, VehicleRepository.php

Who is logged in - every API (spec §3 Single Sign-In)
  Only the PHP session from api/auth/login.php. api/_session.php -> sessionUserId('client'|'courier'|'admin')
  uses AuthService::requireRole(): 401 when nobody is logged in, 403 for another role, and the account is
  read again from the database on every request (a disabled account loses access at once).
  The temporary X-Demo-User header from before the login existed is gone.

Public numbers for visitors - spec §3 (no login)
  GET  public/stats.php     {success, stats:{routes_today:{created, completed}, couriers, vehicles:{total, by_type:[{type,total}]}}}
                            routes made today, active couriers, approved vehicles by type - totals only, no personal data.
                            Shown on the homepage (frontend/js/homepage.js).
  Rules: StatsService::publicSummary()   SQL: StatsRepository::routesToday(), activeCouriers(), approvedVehiclesByType()

Customer service requests (api/support/)   DB: database/cms_database.sql (Part 6)
  POST support/submit.php        NO login: {"name","email","tracking": "RR-1042" or "","message"} -> {request:{request_id, created_at}}
                                 Same rules as the form. The tracking number is stored as typed; the staff list shows
                                 that order's status when it exists (RR-1006 = order 6).
                                 Spam: hidden "website" field + at most 5 requests per browser session per hour.
  GET  support/list.php          staff: every request, open ones first, newest first
  POST support/mark_handled.php  staff: {"request_id"} -> Handled, with who and when
  Rules: services/SupportService.php   SQL: repositories/SupportRepository.php

Pricing - spec §5 (api/pricing/)
  GET  pricing/rates.php    public: {success, pricing:{fee_base, rate_km, rate_kg, updated_at, updated_by}}
                            used by the client's price preview and the admin form (data.js pdpLoadPricing())
  POST pricing/update.php   ADMIN, session only (no X-Demo-User): {"fee_base": 2.50, "rate_km": 0.40, "rate_kg": 0.30}
                            each 0..max (1000 / 100 / 100), at most 2 decimals -> 400 {error, field} otherwise
                            Saved in pricing_config (with updated_by); NEW orders use it, existing orders keep their price.
  Rules: services/PricingService.php   SQL: repositories/PricingRepository.php
