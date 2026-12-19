---
name: resource-pattern
user-invocable: false
description: Use when adding or scaffolding a new CRUD resource (Controller + Create/Update/Filter Requests + Data + FilterData + Service + Repository + Model + Resource + migration + factory + tests) in this Laravel API template. Covers the app:generate-resource scaffolder, the strict layered pipeline, the Laravel error contract (findOrFail 404, field-keyed ValidationException 422), the XData/XFilterData + MetaData query envelope, repository save()/getPaginated() conventions, BaseModel audit columns, table-name constants, and route registration.
---

# New resource (canonical layered pattern)

Every resource follows the **same** pipeline. Trace `AppVersion` (cleanest CRUD) or `User` (adds auth) before writing a new one — controller, service, repository, request, data, model, resource. Do not invent alternate patterns.

```
Route (routes/api.php)
  → Controller (thin)            app/Http/Controllers/<X>Controller.php
    → Request (validate + map)   app/Http/Requests/<X>Request.php   extends BaseRequest
      → Data (typed transport)   app/Data/<X>Data.php + <X>FilterData.php   extends BaseData
        → Service (business)     app/Services/<X>Service.php
          → Repository (DB)      app/Repositories/<X>Repository.php
            → Model              app/Models/<X>.php   extends BaseModel
  → Resource (JSON shape)        app/Http/Resources/<X>Resource.php
```

**Validate the ask before you scaffold.** A request for "a new resource" is an outcome, not always the right shape — confirm the model/table/endpoints are genuinely new (not an extension of an existing resource, and not contradicted by current migrations/routes) before generating. If the prescribed shape is wrong or a better fit exists, recommend it *with the trade-off* first; scaffolding the wrong resource is still wrong.

## Scaffold first — ALWAYS use the generator

This is the project owner's own tool and the required starting point — do NOT hand-write the layers from scratch. Run it FIRST (the container is normally up; check `docker ps`):

```
docker exec laravel-api bash -c "php artisan app:generate-resource <ModelName>"
```

(`app/Console/Commands/GenerateResourceCommand.php`, stubs in `stubs/resource/`; `GenerateResourceCommandFeatureTest` fails if generated code stops passing `pint --test` against this repo's real host files, so edit a stub and run that test together.) It stamps Controller/CreateRequest/UpdateRequest/FilterRequest/Data/FilterData/Service/Repository/Resource/Model/migration/factory + Unit & Feature test stubs, and — when the Model does not yet exist — it ALSO auto-updates `DatabaseTableConstant` and registers the route block in `routes/api.php`. So generate BEFORE creating any of those files yourself; if the model already exists it skips files and will NOT wire the route. Then fill in the stubs (migration columns, model `casts()`/relations, request `rules()` + `toData()`/`toFilterData()` (the permission checks in `authorize()` are already wired), Data/FilterData fields, service rules, repository queries, Resource relations, factory, test payloads). The generated route block constrains its id with `->whereNumber()`.

## Per-layer responsibilities

**Controller** — constructor-injects the Service only. Build typed data via `$request->toData()` / `toFilterData()`, call the service, return the Resource. No business logic, no Eloquent, **no error branching**:
- create/getById/update → `return new XResource($this->xService->...);` (Laravel answers 201 for a model created in this request)
- getPaginated/getAll → `return XResource::collection($this->xService->...);`
- delete → `Gate::authorize(UserPermission::DELETE_X); $this->xService->delete($xId); return response()->noContent();`
- the route id is the handler's `int $xId` parameter; pass it to the service, never through the Data.

**Requests** (`extends BaseRequest`) — `CreateXRequest` and `UpdateXRequest` (`authorize()` → `Gate::allows(UserPermission::CREATE_X / UPDATE_X)`, `rules()`, `toData()`) and `XFilterRequest` (`rules()` for its filters, `toFilterData()`, `ALLOWED_RELATIONS` / `SORTABLE_FIELDS`). `getById` and `delete` take `GenericRequest`. Use `BaseRequest` helpers, never raw input: `bigDecimal()`, `integer()`, `string()`, `enum($key, Enum::class, $default)`, `boolean($key, $default)`, `arrayIds()`. Set `authUser: $this->getAuthUserData()`, `meta: $this->getMetaData()`. Override `ALLOWED_RELATIONS` / `SORTABLE_FIELDS` only for what the Resource renders and non-hidden columns (rule: `docs/engineering-conventions.md`, "query envelope is server-owned"). Validate enums with `Rule::enum(...)` and uniqueness with `Rule::unique(...)->withoutTrashed()` (plus `->ignore($this->route('xId'))` on update).

**Data** (`extends BaseData`) — `XData` (full record) and `XFilterData` (list params). `BaseData` already carries `id`, audit fields, `authUser`, `meta` — don't redeclare. **`MetaData`** is the universal query envelope (relations/columns/search/sortField/sortDirection/page/perPage/offset/groupBy/filters); repositories read list behavior off `$filterData->meta`.

**Service** — the only place for business rules. Failures are Laravel's exceptions (contract: `docs/engineering-conventions.md`, "Error contract"): a missing record comes from the repository's `findOrFail()` (404); a broken business rule is `throw ValidationException::withMessages(['field' => '...'])` (422). Return payloads directly: `create`/`update`/`getById` → `X`; `getPaginated` → `LengthAwarePaginator`; `getAll` → `Collection`; `delete` and actions → `void`. `update(int $id, XData $data)` and `delete(int $id)` take the id explicitly. Never reintroduce a `ServiceResponseData`/`failed()` pattern, and don't wrap a call in `catch (Throwable)` to turn an unexpected failure into a client error — let it be a logged 500.

**Repository** — plain class, no shared base. `save(XData $data, ?Model $model = null): X` (instantiate when null, assign each column explicitly — `$fillable` is empty — `save()`, `return $model->refresh()`). `findOrFail(int $id, array $relations = [])` (add the owner's `where` for a per-user record, so another user's record is the same 404 as a missing one), `getPaginated()` (apply `meta->relations`/explicit filters/`search`/`orderBy(meta->sortField, meta->sortDirection)`, then `->paginate($data->meta->perPage)`), `getAll()`, `delete(X $model): void`. Domain finders live here too.

**Model** (`extends BaseModel`) — `protected $table = DatabaseTableConstant::<X>;`, `protected $fillable = [];`, a `casts()` method (enums → enum class, money → `BigDecimalCast::class`), relation methods, and a class-level `@property` PHPDoc block. `BaseModel` provides `SoftDeletes`, `HasFactory`, and auto-stamps `created_by`/`updated_by`/`deleted_by` from `Auth::id()` — don't re-implement.

**Resource** — shape the JSON; expose a relation only through its own Resource, `new XResource($this->whenLoaded('rel'))` — `BaseResource` never serializes relations.

## Money / decimals

Any money/decimal column is `Brick\Math\BigDecimal`, never float — cast with `BigDecimalCast`, parse input with `BaseRequest::bigDecimal()`, divide via `App\Utils\MathUtil::divide()`. See the `money-precision` skill.

## Tests

Every resource gets a feature test (and a unit test for non-trivial calc). See `feature-testing` for the harness.

## Formatting — Laravel Pint

After scaffolding and filling in the stubs, run `docker exec laravel-api vendor/bin/pint` (verify with `--test`, then `vendor/bin/phpstan analyse`). Pint applies the `laravel` preset from `pint.json`, adds `declare(strict_types=1);`, and renames test methods to snake_case. Generated code already passes `pint --test` and Larastan; routes constrain ids with `->whereNumber()`, so the controller's `int $xId` parameter is exact. Type-hinting everything (closures too) and full `@param`/`@return`/`@throws` PHPDoc are yours to apply by hand — see `docs/engineering-conventions.md` "Code style".
