# Fashion POS - API

Base URL: `/api` - JSON. Auth: `Authorization: Bearer <token>` (from `POST /api/auth/login`, valid 14 days).
Money is returned as strings with 2 decimals (`"120.50"`). Dates are ISO-8601 UTC; reports use the tenant timezone.
Validation errors: HTTP 422 `{message, errors}`; no permission: 403; not found (or another tenant's record): 404; too many login attempts: 429.
Idempotent sale creation: send a unique `client_uuid` with `POST /api/sales` (a retry returns the same invoice, HTTP 200).
The owner can do everything; other users need the permission listed per endpoint (`-` = any logged-in user).
Exports and the receipt HTML return files/pages, not JSON: `GET /api/exports/{type}` (CSV), `GET /api/sales/{id}/receipt?format=html`.

| Method | Path | Permission | Controller@method |
|---|---|---|---|
| POST | `/api/auth/login` | - | AuthController@login |
| POST | `/api/auth/logout` | - | AuthController@logout |
| POST | `/api/auth/logout-all` | - | AuthController@logoutAll |
| GET | `/api/auth/me` | - | AuthController@me |
| POST | `/api/auth/change-password` | - | AuthController@changePassword |
| GET | `/api/audit-logs` | audit.view | AuditLogController@index |
| GET | `/api/settings` | - | SettingsController@show |
| PUT | `/api/settings` | settings.manage | SettingsController@update |
| GET | `/api/permissions` | roles.manage | PermissionController@index |
| GET | `/api/roles` | roles.manage | RoleController@index |
| POST | `/api/roles` | roles.manage | RoleController@store |
| PUT | `/api/roles/{id}` | roles.manage | RoleController@update |
| DELETE | `/api/roles/{id}` | roles.manage | RoleController@destroy |
| GET | `/api/users` | users.view | UserController@index |
| GET | `/api/users/{id}` | users.view | UserController@show |
| POST | `/api/users` | users.manage | UserController@store |
| PUT | `/api/users/{id}` | users.manage | UserController@update |
| DELETE | `/api/users/{id}` | users.manage | UserController@destroy |
| GET | `/api/branches` | branches.view | BranchController@index |
| POST | `/api/branches` | branches.manage | BranchController@store |
| PUT | `/api/branches/{id}` | branches.manage | BranchController@update |
| DELETE | `/api/branches/{id}` | branches.manage | BranchController@destroy |
| GET | `/api/warehouses` | warehouses.view | WarehouseController@index |
| POST | `/api/warehouses` | warehouses.manage | WarehouseController@store |
| PUT | `/api/warehouses/{id}` | warehouses.manage | WarehouseController@update |
| DELETE | `/api/warehouses/{id}` | warehouses.manage | WarehouseController@destroy |
| GET | `/api/lookups/{type}` | products.view | LookupController@index |
| POST | `/api/lookups/{type}` | products.update | LookupController@store |
| PUT | `/api/lookups/{type}/{id}` | products.update | LookupController@update |
| DELETE | `/api/lookups/{type}/{id}` | products.update | LookupController@destroy |
| GET | `/api/products/import-template` | products.import | ProductImportController@template |
| POST | `/api/products/import` | products.create, products.import | ProductImportController@import |
| GET | `/api/products` | products.view | ProductController@index |
| GET | `/api/products/{id}` | products.view | ProductController@show |
| POST | `/api/products` | products.create | ProductController@store |
| PUT | `/api/products/{id}` | products.update | ProductController@update |
| DELETE | `/api/products/{id}` | products.delete | ProductController@destroy |
| GET | `/api/variants/search` | products.view | VariantController@search |
| POST | `/api/products/{id}/variants` | products.update | VariantController@store |
| PUT | `/api/variants/{id}` | products.update | VariantController@update |
| DELETE | `/api/variants/{id}` | products.update | VariantController@destroy |
| POST | `/api/labels` | products.print_labels | LabelController@__invoke |
| GET | `/api/inventory` | inventory.view | InventoryController@index |
| GET | `/api/inventory/movements` | inventory.view | InventoryController@movements |
| POST | `/api/inventory/receive` | inventory.receive | InventoryController@receive |
| POST | `/api/inventory/adjust` | inventory.adjust | InventoryController@adjust |
| GET | `/api/transfers` | inventory.view | TransferController@index |
| GET | `/api/transfers/{id}` | inventory.view | TransferController@show |
| POST | `/api/transfers` | inventory.transfer | TransferController@store |
| POST | `/api/transfers/{id}/receive` | inventory.receive | TransferController@receive |
| POST | `/api/transfers/{id}/cancel` | inventory.transfer | TransferController@cancel |
| GET | `/api/shifts/current` | shifts.open | ShiftController@current |
| POST | `/api/shifts/open` | shifts.open | ShiftController@open |
| POST | `/api/shifts/{id}/close` | shifts.close | ShiftController@close |
| GET | `/api/shifts` | shifts.view | ShiftController@index |
| GET | `/api/shifts/{id}` | shifts.view | ShiftController@show |
| GET | `/api/sales` | sales.view | SaleController@index |
| GET | `/api/sales/{id}` | sales.view | SaleController@show |
| POST | `/api/sales` | sales.create | SaleController@store |
| POST | `/api/sales/{id}/void` | sales.void | SaleController@void |
| POST | `/api/sales/{id}/refund` | sales.return | SaleController@refund |
| GET | `/api/sales/{id}/receipt` | sales.view | ReceiptController@show |
| GET | `/api/reports/overview` | reports.view | ReportController@overview |
| GET | `/api/reports/sales` | reports.view | ReportController@sales |
| GET | `/api/reports/products` | reports.view | ReportController@products |
| GET | `/api/reports/stock` | reports.view | ReportController@stock |
| GET | `/api/reports/shifts` | reports.view | ReportController@shifts |
| GET | `/api/reports/profit-loss` | reports.view | ReportController@profitLoss |
| GET | `/api/reports/expenses` | reports.view | ReportController@expenses |
| GET | `/api/reports/debts` | reports.view | ReportController@debts |
| GET | `/api/customers` | customers.view | CustomerController@index |
| GET | `/api/customers/{id}` | customers.view | CustomerController@show |
| GET | `/api/customers/{id}/ledger` | customers.view | CustomerController@ledger |
| POST | `/api/customers` | customers.manage | CustomerController@store |
| PUT | `/api/customers/{id}` | customers.manage | CustomerController@update |
| DELETE | `/api/customers/{id}` | customers.manage | CustomerController@destroy |
| POST | `/api/customers/{id}/adjust` | customers.manage | CustomerController@adjust |
| POST | `/api/customers/{id}/payments` | customers.collect | CustomerController@pay |
| GET | `/api/suppliers` | suppliers.view | SupplierController@index |
| GET | `/api/suppliers/{id}` | suppliers.view | SupplierController@show |
| GET | `/api/suppliers/{id}/ledger` | suppliers.view | SupplierController@ledger |
| POST | `/api/suppliers` | suppliers.manage | SupplierController@store |
| PUT | `/api/suppliers/{id}` | suppliers.manage | SupplierController@update |
| DELETE | `/api/suppliers/{id}` | suppliers.manage | SupplierController@destroy |
| POST | `/api/suppliers/{id}/returns` | suppliers.manage | SupplierController@returnGoods |
| POST | `/api/suppliers/{id}/payments` | suppliers.pay | SupplierController@pay |
| GET | `/api/expense-categories` | expenses.view | ExpenseController@categories |
| POST | `/api/expense-categories` | expenses.manage | ExpenseController@storeCategory |
| PUT | `/api/expense-categories/{id}` | expenses.manage | ExpenseController@updateCategory |
| DELETE | `/api/expense-categories/{id}` | expenses.manage | ExpenseController@destroyCategory |
| GET | `/api/expenses` | expenses.view | ExpenseController@index |
| POST | `/api/expenses` | expenses.manage | ExpenseController@store |
| PUT | `/api/expenses/{id}` | expenses.manage | ExpenseController@update |
| DELETE | `/api/expenses/{id}` | expenses.manage | ExpenseController@destroy |
| GET | `/api/stocktakes` | inventory.view | StocktakeController@index |
| GET | `/api/stocktakes/{id}` | inventory.view | StocktakeController@show |
| POST | `/api/stocktakes` | inventory.count | StocktakeController@store |
| POST | `/api/stocktakes/{id}/count` | inventory.count | StocktakeController@count |
| POST | `/api/stocktakes/{id}/cancel` | inventory.count | StocktakeController@cancel |
| POST | `/api/stocktakes/{id}/apply` | inventory.adjust | StocktakeController@apply |
| GET | `/api/exports/{type}` | reports.export | ExportController@download |
