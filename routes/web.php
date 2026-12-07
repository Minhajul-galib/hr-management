<?php

use App\Http\Controllers\AcrAppraisalController;
use App\Http\Controllers\AcrAuthorityController;
use App\Http\Controllers\AcrTemplateDesignController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\MasterDataController;
use App\Support\Acr\AcrPermissions;
use App\Support\AuditPermissions;
use App\Support\Employees\EmployeePermissions;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\EmployeeDetailController;
use App\Support\MasterData\MasterDataRegistry;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\HolidayController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    if (Auth::check()) {
        return redirect()->route('dashboard');
    }
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

Route::get('/dashboard', [DashboardController::class, 'index'])->middleware(['auth', 'verified'])->name('dashboard');

Route::get('/credits', function () {
    return Inertia::render('Credits');
})->middleware(['auth'])->name('credits');

Route::get('/documentation', function () {
    abort_unless(auth()->user()->hasRole('Super System Admin') || auth()->user()->can('view documentation'), 403);
    return Inertia::render('Documentation');
})->middleware(['auth'])->name('documentation');

Route::get('/home', function () {
    return redirect()->route('dashboard');
})->middleware(['auth', 'verified']);

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar.index');
    Route::post('/calendar/events', [CalendarController::class, 'store'])->name('calendar.events.store');
    Route::patch('/calendar/events/{event}', [CalendarController::class, 'update'])->name('calendar.events.update');
    Route::delete('/calendar/events/{event}', [CalendarController::class, 'destroy'])->name('calendar.events.destroy');

    // Holidays: each action has its own permission; `manage holidays` is full access.
    Route::prefix('calendar/holidays')->name('calendar.holidays.')->group(function () {
        $can = fn (string $action) => 'permission:'.implode('|', MasterDataRegistry::allowing(MasterDataRegistry::HOLIDAYS, $action));

        Route::get('/setup', [HolidayController::class, 'index'])
            ->middleware('permission:'.implode('|', MasterDataRegistry::holidayPermissionNames()))->name('setup');
        Route::get('/template', [HolidayController::class, 'template'])->middleware($can('import'))->name('template');
        Route::post('/', [HolidayController::class, 'store'])->middleware($can('create'))->name('store');
        Route::post('/settings', [HolidayController::class, 'updateSettings'])->middleware($can('edit'))->name('settings.update');
        Route::post('/import', [HolidayController::class, 'import'])->middleware($can('import'))->name('import');
        Route::put('/{holiday}', [HolidayController::class, 'update'])->middleware($can('edit'))->whereNumber('holiday')->name('update');
        Route::delete('/{holiday}', [HolidayController::class, 'destroy'])->middleware($can('delete'))->whereNumber('holiday')->name('destroy');
    });

    Route::prefix('impersonate')->name('impersonate.')->group(function () {
        // POST, not GET: this changes who the caller is authenticated as, so
        // it must go through CSRF verification like any other state change —
        // a GET route here would let a plain <img>/<a> on another site force
        // an admin's browser to switch sessions with no confirmation.
        Route::post('/start/{user}', [\App\Http\Controllers\ImpersonationController::class, 'start'])->name('start');
        Route::post('/stop', [\App\Http\Controllers\ImpersonationController::class, 'stop'])->name('stop');
    });

    Route::middleware('permission:access todo')->group(function () {
        Route::post('/calendar/todos', [CalendarController::class, 'storeTodo'])->name('calendar.todos.store');
        Route::patch('/calendar/todos/{todo}', [CalendarController::class, 'updateTodo'])->name('calendar.todos.update');
        Route::patch('/calendar/todos/order', [CalendarController::class, 'updateTodoOrder'])->name('calendar.todos.order');
        Route::post('/calendar/todos/order', [CalendarController::class, 'updateTodoOrder'])->name('calendar.todos.order.post');
        Route::delete('/calendar/todos/{todo}', [CalendarController::class, 'destroyTodo'])->name('calendar.todos.destroy');
    });

    Route::get('/todos', [\App\Http\Controllers\TodoController::class, 'index'])->middleware('permission:access todo')->name('todos.index');

    Route::get('/notifications', [\App\Http\Controllers\NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{notification}/read', [\App\Http\Controllers\NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [\App\Http\Controllers\NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');

    // Units: any unit permission opens the list; each change needs its own permission
    // (`manage units` is the full-access one), matching what the Units page shows.
    // Static paths (/units/create, /units/import) are registered before /units/{unit}.
    Route::middleware('permission:manage units|create units')->group(function () {
        Route::get('/units/create', [\App\Http\Controllers\UnitController::class, 'create'])->name('units.create');
        Route::post('/units', [\App\Http\Controllers\UnitController::class, 'store'])->name('units.store');
        // The Excel import is the same reviewed import the other masters use (preview → review → import),
        // part of adding units, so it needs no permission of its own. See MasterDataRegistry::standalone().
        Route::post('/units/import', [MasterDataController::class, 'import'])->defaults('type', 'units')->name('units.import');
        Route::post('/units/import/preview', [MasterDataController::class, 'preview'])->defaults('type', 'units')->name('units.import.preview');
        Route::post('/units/import/check', [MasterDataController::class, 'check'])->defaults('type', 'units')->name('units.import.check');
        Route::get('/units/template/download', [MasterDataController::class, 'template'])->defaults('type', 'units')->name('units.template');
    });
    Route::middleware('permission:manage units|edit units')->group(function () {
        Route::get('/units/{unit}/edit', [\App\Http\Controllers\UnitController::class, 'edit'])->name('units.edit');
        Route::match(['put', 'patch'], '/units/{unit}', [\App\Http\Controllers\UnitController::class, 'update'])->name('units.update');
    });
    Route::middleware('permission:manage units|delete units')->group(function () {
        Route::delete('/units/{unit}', [\App\Http\Controllers\UnitController::class, 'destroy'])->name('units.destroy');
        Route::post('/units/{id}/restore', [\App\Http\Controllers\UnitController::class, 'restore'])->name('units.restore');
        Route::delete('/units/{id}/force', [\App\Http\Controllers\UnitController::class, 'forceDestroy'])->name('units.force-destroy');
    });
    // Exporting is reading what the list already shows. Registered before /units/{unit} so "export" is not taken for an id.
    Route::get('/units/export', [MasterDataController::class, 'export'])->defaults('type', 'units')->middleware('permission:manage units|view units')->name('units.export');
    Route::middleware('permission:manage units|view units|create units|edit units|delete units')->group(function () {
        Route::get('/units', [\App\Http\Controllers\UnitController::class, 'index'])->name('units.index');
        Route::get('/units/{unit}', [\App\Http\Controllers\UnitController::class, 'show'])->name('units.show');
    });

    // Employee Information: the list and an employee's file need `view employees`, the Excel import `import employees`,
    // the add form `create employees`, the edit form `edit employees` (`manage employees` is full access). NID and salary are separate permissions, checked in the controller.
    // /import/... is registered before /{employee} so "import" is not taken for an id.
    Route::prefix('employees')->name('employees.')->group(function () {
        Route::middleware(EmployeePermissions::middleware('import'))->prefix('import')->name('import.')->group(function () {
            Route::get('/template', [EmployeeController::class, 'template'])->name('template');
            Route::post('/preview', [EmployeeController::class, 'importPreview'])->name('preview');
            Route::post('/recheck', [EmployeeController::class, 'importRecheck'])->name('recheck');
            Route::post('/confirm', [EmployeeController::class, 'importConfirm'])->name('confirm');
        });
        // The add / edit form. /create and /lookup are registered before /{employee} so they are not taken for an id.
        Route::middleware(EmployeePermissions::middleware('create'))->group(function () {
            Route::get('/create', [EmployeeController::class, 'create'])->name('create');
            Route::post('/', [EmployeeController::class, 'store'])->name('store');
        });
        Route::middleware('permission:'.implode('|', EmployeePermissions::allowingForm()))->get('/lookup', [EmployeeController::class, 'lookup'])->name('lookup');
        Route::middleware(EmployeePermissions::middleware('edit'))->group(function () {
            Route::get('/{employee}/edit', [EmployeeController::class, 'edit'])->whereNumber('employee')->name('edit');
            Route::put('/{employee}', [EmployeeController::class, 'update'])->whereNumber('employee')->name('update');
        });
        Route::middleware(EmployeePermissions::middleware('view'))->group(function () {
            Route::get('/', [EmployeeController::class, 'index'])->name('index');
            Route::get('/{employee}', [EmployeeController::class, 'show'])->name('show');
        });
    });

    // The "view all" pages behind the Employee Information links: one table across every employee. Same permission.
    Route::middleware(EmployeePermissions::middleware('view'))->prefix('employee-details')->name('employee-details.')->group(function () {
        foreach (EmployeeDetailController::SECTIONS as $section) {
            Route::get("/{$section}", [EmployeeDetailController::class, 'index'])->defaults('section', $section)->name($section);
        }
    });

    // ACR (Performance Appraisal) of employees, under Employee Information. Any ACR permission opens the module and
    // shows the ACRs the person reaches (App\Support\Acr\AcrAccess); each action then needs its own permission
    // (`manage acr` is full access). /create, /lookup and /authorized-persons come before /{appraisal}.
    Route::middleware('permission:'.implode('|', AcrPermissions::opening()))->prefix('acr')->name('acr.')->group(function () {
        Route::get('/', [AcrAppraisalController::class, 'index'])->name('index');

        Route::middleware('permission:'.AcrPermissions::MANAGE)->group(function () {
            Route::get('/authorized-persons', [AcrAuthorityController::class, 'index'])->name('authorities.index');
            Route::put('/authorized-persons/{department}', [AcrAuthorityController::class, 'update'])->whereNumber('department')->name('authorities.update');
        });

        Route::middleware(AcrPermissions::middleware('appraise'))->group(function () {
            Route::get('/lookup', [AcrAppraisalController::class, 'lookup'])->name('lookup');
            Route::get('/create', [AcrAppraisalController::class, 'create'])->name('create');
            Route::post('/', [AcrAppraisalController::class, 'store'])->name('store');
            Route::get('/{appraisal}/edit', [AcrAppraisalController::class, 'edit'])->whereNumber('appraisal')->name('edit');
            Route::put('/{appraisal}', [AcrAppraisalController::class, 'update'])->whereNumber('appraisal')->name('update');
        });

        Route::middleware(AcrPermissions::middleware('approve'))->group(function () {
            Route::post('/{appraisal}/approve', [AcrAppraisalController::class, 'approve'])->whereNumber('appraisal')->name('approve');
            Route::post('/{appraisal}/return', [AcrAppraisalController::class, 'sendBack'])->whereNumber('appraisal')->name('return');
        });
        Route::post('/{appraisal}/reopen', [AcrAppraisalController::class, 'reopen'])->middleware(AcrPermissions::middleware('reopen'))->whereNumber('appraisal')->name('reopen');
        Route::delete('/{appraisal}', [AcrAppraisalController::class, 'destroy'])->middleware(AcrPermissions::middleware('delete'))->whereNumber('appraisal')->name('destroy');

        Route::get('/{appraisal}', [AcrAppraisalController::class, 'show'])->whereNumber('appraisal')->name('show');
        Route::get('/{appraisal}/print', [AcrAppraisalController::class, 'print'])->whereNumber('appraisal')->name('print');
    });

    // Internal Audit (Compliance): any audit permission opens the module; each action then needs its
    // own (`manage audits` is full access). See App\Support\AuditPermissions. /create is registered
    // before /{audit} so it is not taken for an audit id.
    Route::middleware('permission:'.implode('|', AuditPermissions::opening()))->prefix('audits')->name('audits.')->group(function () {
        Route::get('/', [AuditController::class, 'index'])->name('index');

        Route::middleware(AuditPermissions::middleware('create'))->group(function () {
            Route::get('/create', [AuditController::class, 'create'])->name('create');
            Route::post('/', [AuditController::class, 'store'])->name('store');
        });

        Route::middleware(AuditPermissions::middleware('edit'))->group(function () {
            Route::get('/{audit}/edit', [AuditController::class, 'edit'])->name('edit');
            Route::put('/{audit}', [AuditController::class, 'update'])->name('update');
        });

        Route::delete('/{audit}', [AuditController::class, 'destroy'])->middleware(AuditPermissions::middleware('delete'))->name('destroy');
        Route::post('/{audit}/reopen', [AuditController::class, 'reopen'])->middleware(AuditPermissions::middleware('reopen'))->name('reopen');

        Route::get('/{audit}', [AuditController::class, 'show'])->name('show');
        Route::get('/{audit}/print', [AuditController::class, 'print'])->name('print');
        Route::patch('/findings/{finding}/cap', [AuditController::class, 'updateCap'])
            ->middleware(AuditPermissions::middleware('cap'))
            ->name('findings.cap');
    });

    Route::middleware('permission:manage roles')->group(function () {
        Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
        Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
        Route::patch('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
        Route::patch('/roles/{role}/permissions', [RoleController::class, 'updatePermissions'])->name('roles.permissions.update');
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');
    });

    Route::middleware('permission:manage users')->group(function () {
        Route::resource('users', \App\Http\Controllers\UserController::class);
        Route::post('/users/{id}/restore', [\App\Http\Controllers\UserController::class, 'restore'])->name('users.restore');
        Route::delete('/users/{id}/force', [\App\Http\Controllers\UserController::class, 'forceDestroy'])->name('users.force-destroy');
    });

    Route::middleware('permission:manage notification settings')->group(function () {
        Route::get('/notification-settings', [\App\Http\Controllers\NotificationController::class, 'index'])->name('notification-settings.index');
    });

    // HR master data (departments, designations, grades, ...). Each master gets its own
    // routes and permissions: `designations.store` needs `create designations` or full
    // access (`manage designations`), and so on; see App\Support\MasterData\MasterDataRegistry.
    foreach (MasterDataRegistry::all() as $key => $master) {
        $permission = $master['permission'];
        // "permission:a|b" lets through anyone holding either: the action's own permission or full access.
        $can = fn (string $action) => 'permission:'.implode('|', MasterDataRegistry::allowing($permission, $action));

        Route::prefix("master-data/{$key}")->name("{$key}.")->group(function () use ($key, $master, $can) {
            // Any permission on the master opens its screen; the page then shows only what the role may do.
            Route::get('/', [MasterDataController::class, 'index'])
                ->defaults('type', $key)
                ->middleware('permission:'.implode('|', MasterDataRegistry::opening($master)))
                ->name('index');

            Route::post('/', [MasterDataController::class, 'store'])->defaults('type', $key)->middleware($can('create'))->name('store');
            Route::put('/{id}', [MasterDataController::class, 'update'])->defaults('type', $key)->middleware($can('edit'))->whereNumber('id')->name('update');
            Route::delete('/{id}', [MasterDataController::class, 'destroy'])->defaults('type', $key)->middleware($can('delete'))->whereNumber('id')->name('destroy');
            // Ticked rows at once: move to the Trash, restore, or delete for good (all need `delete`).
            Route::post('/bulk', [MasterDataController::class, 'bulk'])->defaults('type', $key)->middleware($can('delete'))->name('bulk');

            if (isset($master['import'])) {
                Route::get('/export', [MasterDataController::class, 'export'])->defaults('type', $key)->middleware($can('export'))->name('export');

                Route::middleware($can('import'))->group(function () use ($key) {
                    Route::get('/template', [MasterDataController::class, 'template'])->defaults('type', $key)->name('template');
                    Route::post('/import', [MasterDataController::class, 'import'])->defaults('type', $key)->name('import');
                    Route::post('/import/preview', [MasterDataController::class, 'preview'])->defaults('type', $key)->name('import.preview');
                    Route::post('/import/check', [MasterDataController::class, 'check'])->defaults('type', $key)->name('import.check');
                });
            }
        });
    }

    // ACR Templates > Design form: the parts and items of one template's form. Opening it needs any ACR template
    // permission; saving it needs `edit acr templates` (or full access).
    Route::prefix('master-data/acr-templates')->name('acr-templates.')->group(function () {
        $master = MasterDataRegistry::find('acr-templates');
        Route::get('/{id}/design', [AcrTemplateDesignController::class, 'edit'])
            ->middleware('permission:'.implode('|', MasterDataRegistry::opening($master)))->whereNumber('id')->name('design');
        Route::put('/{id}/design', [AcrTemplateDesignController::class, 'update'])
            ->middleware('permission:'.implode('|', MasterDataRegistry::allowing('acr templates', 'edit')))->whereNumber('id')->name('design.update');
    });

    // Grades & Pay Scales: the salary formulas grades are paid by. Adding, changing and deleting a
    // formula need `create`, `edit` and `delete grades` (or full access); the editor's live preview
    // needs either of the first two.
    Route::prefix('master-data/grades/pay-scales')->name('grades.pay-scales.')->group(function () {
        $can = fn (string ...$actions) => 'permission:'.implode('|', array_unique(array_merge(...array_map(fn ($a) => MasterDataRegistry::allowing('grades', $a), $actions))));
        $controller = \App\Http\Controllers\GradePayScaleController::class;

        Route::post('/preview', [$controller, 'preview'])->middleware($can('create', 'edit'))->name('preview');
        Route::post('/', [$controller, 'store'])->middleware($can('create'))->name('store');
        Route::put('/{payScale}', [$controller, 'update'])->middleware($can('edit'))->whereNumber('payScale')->name('update');
        Route::delete('/{payScale}', [$controller, 'destroy'])->middleware($can('delete'))->whereNumber('payScale')->name('destroy');
    });

    // Designations: the categories each designation belongs to (Merchandising, Machine Operators, ...).
    // Adding, renaming and deleting one need `create`, `edit` and `delete designations` (or full access).
    Route::prefix('master-data/designations/categories')->name('designations.categories.')->group(function () {
        $can = fn (string $action) => 'permission:'.implode('|', MasterDataRegistry::allowing('designations', $action));
        $controller = \App\Http\Controllers\DesignationCategoryController::class;

        Route::post('/', [$controller, 'store'])->middleware($can('create'))->name('store');
        Route::put('/{category}', [$controller, 'update'])->middleware($can('edit'))->whereNumber('category')->name('update');
        // What a category holds and in what order, saved after each drag.
        Route::put('/{category}/designations', [$controller, 'arrange'])->middleware($can('edit'))->whereNumber('category')->name('arrange');
        Route::delete('/{category}', [$controller, 'destroy'])->middleware($can('delete'))->whereNumber('category')->name('destroy');
    });

    // Designations: the "Level set" and "Categories set" pages, opened from buttons on the Designations
    // page. Whoever can open Designations can open them.
    Route::prefix('master-data/designations')->name('designations.')
        ->middleware('permission:'.implode('|', MasterDataRegistry::opening(MasterDataRegistry::find('designations'))))
        ->group(function () {
            Route::get('/level-set', [\App\Http\Controllers\DesignationLevelController::class, 'index'])->name('level-set');
            Route::get('/category-set', [\App\Http\Controllers\DesignationCategoryController::class, 'index'])->name('category-set');
        });

    // Designations: the levels (1st, 2nd, 3rd ...) each designation is ranked in. Adding, renaming,
    // ordering, filling and deleting them follow `create`, `edit` and `delete designations` (or full access).
    Route::prefix('master-data/designations')->name('designations.')->group(function () {
        $can = fn (string $action) => 'permission:'.implode('|', MasterDataRegistry::allowing('designations', $action));
        $controller = \App\Http\Controllers\DesignationLevelController::class;

        Route::post('/levels', [$controller, 'store'])->middleware($can('create'))->name('levels.store');
        // The whole order of the levels, saved after one is dragged to a new place.
        Route::put('/levels/order', [$controller, 'reorder'])->middleware($can('edit'))->name('levels.reorder');
        Route::put('/levels/{level}', [$controller, 'update'])->middleware($can('edit'))->whereNumber('level')->name('levels.update');
        Route::delete('/levels/{level}', [$controller, 'destroy'])->middleware($can('delete'))->whereNumber('level')->name('levels.destroy');
        // The level one designation is in, saved after it is dragged into a level (or back out).
        Route::put('/{designation}/level', [$controller, 'assign'])->middleware($can('edit'))->whereNumber('designation')->name('level.assign');
    });

    // Departments: the "Ladder set" page, where a department is dragged into the designation
    // category (ladder of job titles) it follows. Whoever can open Departments can open the page;
    // a drag needs `edit departments` (or full access).
    Route::prefix('master-data/departments')->name('departments.')->group(function () {
        $controller = \App\Http\Controllers\DepartmentLadderController::class;

        Route::get('/ladder-set', [$controller, 'index'])
            ->middleware('permission:'.implode('|', MasterDataRegistry::opening(MasterDataRegistry::find('departments'))))
            ->name('ladder-set');
        Route::put('/{department}/ladder', [$controller, 'update'])
            ->middleware('permission:'.implode('|', MasterDataRegistry::allowing('departments', 'edit')))
            ->whereNumber('department')->name('ladder.update');
    });

    Route::middleware('permission:manage settings')->group(function () {
        Route::get('/settings', [\App\Http\Controllers\SettingController::class, 'index'])->name('settings.index');
        Route::post('/settings', [\App\Http\Controllers\SettingController::class, 'update'])->name('settings.update');
    });
});

require __DIR__.'/clifto-talk.php';

require __DIR__.'/auth.php';
