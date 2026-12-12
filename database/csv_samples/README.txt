Sample files for the admin CSV import (4_admin.html -> "CSV import / export").
Import them in this order on a freshly imported database (schema.sql ... support_requests.sql):

1_users_sample.csv     table "users"    - client Diana, active courier Duarte, courier Pedro (waits for approval)
2_staff_sample.csv     table "staff"    - Johan and Elin (wait for the admin's approval)
3_vehicles_sample.csv  table "vehicles" - Duarte's approved bike (becomes his active vehicle), Pedro's van (to review)
4_orders_sample.csv    table "orders"   - 3 orders for Carla ("client") and Diana, priced by the server, 'Awaiting Payment'
5_users_with_errors.csv  table "users"  - shows the checks: 4 wrong rows -> NOTHING is imported, not even the good row

Passwords in these files are the demo passwords (e.g. diana / diana1234). They are hashed when imported.
Importing the same file twice is refused (username / email / plate already exists).
