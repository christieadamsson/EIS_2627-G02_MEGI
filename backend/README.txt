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
