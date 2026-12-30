Version: V1.0.0

#  Trigger Functions

PostgreSQL triggers maintain grid, ward and chart summaries when source data changes. Summary calculations run synchronously by default. Deployments can enable a database-backed refresh queue for five existing summary functions.

## Synchronous summary trigger installation

Run `php artisan buildfunction:updatecount` to install the configured synchronous functions and triggers from `config/fnc_n_tgr.php`. The command runs inside a transaction and refuses to overwrite functions while the summary queue is enabled. Disable the queue first if these definitions need to be reinstalled.

## Queued summary refresh

The installed triggers and their event conditions determine which writes request a refresh. The five supported functions are:

| Existing trigger function in `public` | Source table | Summary |
| --- | --- | --- |
| `fnc_set_roadline()` | `utility_info.roads` | Road lengths by grid and ward |
| `fnc_set_buildings()` | `building_info.buildings` | Building measures by grid and ward |
| `fnc_set_containments()` | `fsm.containments` | Containment counts by grid and ward |
| `fnc_set_builtupperwardsummary()` | `fsm.containments` | Built-up containment statistics by ward |
| `fnc_set_landusesummary()` | `fsm.containments` | Containment statistics by land-use class |

`app/Console/Commands/ManageSummaryRefresh.php` manages the queue. Enabling saves the installed function definitions, installs callable `public.imis_refresh_*` routines, and replaces the five trigger function bodies with enqueue operations in one database transaction. Laravel writes and direct imports record requests as part of their source transactions. Requests are tracked per summary across the database. Multiple committed writes can be covered by one full refresh.

### Deployment and operations

Use the intended database and a deployment role with permission to create the queue objects and lock the three source tables, and with ownership rights to replace the existing functions. Verify that each original PostgreSQL trigger function is installed and has an enabled trigger. Assign at least one active user to an eligible web role: **Municipality - Super Admin**, **Municipality - IT Admin**, or **Super Admin**.

| Command | Effect |
| --- | --- |
| `php artisan summaries:refresh enable` | Enables queued refresh and creates an initial pending revision for all five summaries. |
| `php artisan summaries:refresh work` | Attempts pending refreshes. The command also runs by default when no action is supplied. With the queue disabled, it exits successfully. |
| `php artisan summaries:refresh retry` | Resets attempts on all pending revisions so the worker can pick them up again. |
| `php artisan summaries:refresh disable` | Locks source writes, refreshes all five summaries, restores the saved function definitions and removes the queue objects in one transaction. Use this before rolling back application code. |

`app/Console/Kernel.php` schedules the worker in the background every minute. Ensure the deployment invokes Laravel's scheduler every minute and check registration with `php artisan schedule:list`. The worker uses database advisory locks to coordinate with overlapping runs and queue management. Summary values can lag behind committed source writes until the worker succeeds.

The worker creates Queued, Succeeded and Failed web notifications for active users in the eligible roles. Refresh attempts use a 3-second database lock timeout and a 45-second statement timeout. After three failed attempts, the summary remains pending until an administrator investigates and runs `retry`. Check the application log for the underlying error.

Use this read-only query after enabling to check backlog and retry state:

```sql
SELECT summary, revision, completed_revision, attempts, requested_at
FROM public.imis_summary_refresh_requests
WHERE revision > completed_revision
ORDER BY requested_at;
```

Rehearse a Laravel write, a direct import and a rolled-back write on an isolated database. Compare refreshed totals with the synchronous results, check the notifications and retry flow, and verify that `disable` restores synchronous updates.

## On-demand grid and ward recalculation commands

These Artisan commands run SQL updates directly against `layer_info.grids` and `layer_info.wards` when invoked. The Laravel scheduler in `app/Console/Kernel.php` registers none of them as scheduled tasks. Table changes invoke the installed PostgreSQL triggers described above according to each trigger's event rules.

| Artisan command | Class in `app/Console/Commands/` | What it recalculates |
| --- | --- | --- |
| `php artisan updatecount:applications` | `GridsnWardpl_whenApplicationCron.php` | Sets `no_emptying` by counting application rows linked by BIN to buildings whose geometry intersects each grid or ward. |
| `php artisan updatecount:buildings` | `GridsnWardpl_whenBuildingCron.php` | Recalculates building totals, counts by structure and sanitation type, and people and households served. |
| `php artisan updatecount:containments` | `GridsnWardpl_whenContainmentCron.php` | Sets `no_contain` to the total number of non-deleted containment records whose geometries are contained by each grid or ward. |
| `php artisan updatecount:roadlines` | `GridsnWardpl_whenRoadlineCron.php` | Sets `total_rdlen` to the summed length of non-deleted road segments clipped to each grid or ward, in kilometres rounded to two decimals. |

## Map tool SQL function installation

Run `php artisan buildfunction:maptool` to install the callable PostgreSQL functions defined in `config/qry_maptool.php`. `app/Console/Commands/MapTool_QryCron.php` drops and recreates these functions. The application calls them explicitly when running the corresponding map tools.

- `fnc_getPointBufferBuildings` takes longitude, latitude and a distance and returns building counts by sanitation technology for the point buffer.
- `fnc_getBufferPolygonBuildings` takes a geometry and a buffer distance and returns building counts by sanitation technology for the buffered area.
- `get_ctpt_dependent_buildings_wreturngeom_linestring` takes a toilet's building identifier and returns geometries linking it to dependent buildings.

## TaxPaymentDataImport.php

Description: Import of Tax data from excel/csv file to database

app\\Console\\Commands\\TaxPaymentDataImport.php

Command : php artisan import:tax

handle()

-   The command starts by recording the current time (\$start_time) to calculate the execution time later.
-   It accesses the storage disk named 'importtax' to locate the Excel/CSV files.
-   It retrieves the filename of the first file in the storage directory.
-   It truncates the tax_payments table and restarts its identity sequence to ensure a clean import.
-   It imports the data from the Excel/CSV file into the database using the TaxImport class.
-   It records the end time of the execution and calculates the total execution time.
-   It logs a message indicating the successful import of tax data along with the execution time.
-   It also displays an informational message about the successful import and the execution time.

## TaxPaymentFunctionBuild

Description: Creates Functions to create table and update building owner when new tax data is imported

app\\Console\\Commands\\TaxPaymentFunctionsBuild.php

Command : php artisan buildfunction:tax

handle()

The handle function calls the function stored in

-   fnc_create_taxpaymentstatus
    -   creates a materialized view named tax_payment_status with few steps of operations. The view tax_payment_status is created with calculated due_years based on last_payment_date (default value:99) and Match value based on the presence of bin in the system.
-   fnc_updonimprt_gridnward_tax
    -   updates proportion column in tables ‘wards’ and ‘grids’.

## WaterSupplyDataImport.php

Description: The code imports Water Supply data from an Excel/CSV file into the database by first selecting the file from storage, truncating the watersupply_payments table, resetting its identity column sequence, and then executing the import using a custom import class named WaterSupplyImport.

app\\Console\\Commands\\WaterSupplyDataImport.php

Command : php artisan import:watersupply;

handle()

-   Itrecords the start time of the data import process.
-   It retrieves the file path from the storage disk named 'importwatersupply' and sanitizes it for use.
-   It selects the first file from the list of contents in the 'importwatersupply' disk.
-   It truncates the watersupply_payments table, resets its identity column sequence, and imports data from the selected file using the WaterSupplyImport class.
-   It records the end time of the data import process, logs the import success message along with the execution time, and returns a success status for the command execution.

## WaterSupplyFunctionBuild**

Description: Creates Functions to create table and update building owner when new water supply payment data is imported

app\\Console\\Commands\\WaterSupplyFunctionBuild

Command : php artisan buildfunction:watersupply

handle()

The handle function calls the function stored in

-   fnc_create\_ watersupplystatus
    -   creates a materialized view named watersupply_payment_status with few steps of operations. The view watersupply_payment_status is created with calculated due_years based on last_payment_date (default value:99) and Match value based on the presence of bin in the system.
-   fnc_updonimprt_gridnward\_ watersupply
    -   updates proportion column in tables ‘wards’ and ‘grids’.
