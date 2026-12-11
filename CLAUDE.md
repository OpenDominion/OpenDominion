# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

OpenDominion is a PHP 8.5 / Laravel 13 application - a free and open-source clone of the original Dominion browser-based fantasy war game. It's a persistent browser-based game (PBBG) where players manage dominions in realms and compete through military, magic, and espionage.

**Note on Laravel structure**: Despite running on Laravel 13, this app retains the legacy bootstrap layout — `bootstrap/app.php` binds custom kernels at `src/Http/Kernel.php` and `src/Console/Kernel.php` rather than using the streamlined `Application::configure()` pattern introduced in Laravel 11. Middleware is still registered in `src/Http/Kernel.php`; scheduled tasks are still in `src/Console/Kernel.php::schedule()`. The Laravel 12 advice in the boost guidelines below about `bootstrap/app.php` / `withMiddleware()` does **not** apply to this project.

## Architecture

**Custom Laravel Structure**: The application uses a non-standard Laravel structure with source code in `/src/` instead of `/app/`:

- `/src/` - Main application code (custom namespace: `OpenDominion\`)
- `/app/` - Laravel resources (config, database, views, routes)
- PSR-4 autoloading: `"OpenDominion\\": "src/"`

**Key Directories:**
- `/src/Models/` - Eloquent models (User, Dominion, Realm, etc.)
- `/src/Services/` - Business logic services
- `/src/Calculators/` - Game mechanics calculations
- `/src/Helpers/` - Domain utility classes
- `/src/Http/Controllers/` - Application controllers
- `/app/database/migrations/` - 120+ migration files
- `/tests/` - Comprehensive test suite (Feature, Unit, Http)

## Development Commands

**Environment Setup:**
```bash
cp .env.example .env
composer install
npm install
php artisan key:generate
php artisan migrate
```

**Development Server:**
```bash
php artisan serve  # Starts server at http://localhost:8000
```

**Asset Compilation:**
```bash
npm run dev        # Development build
npm run watch      # Watch for changes
npm run prod       # Production build
```

**Testing:**
```bash
./vendor/bin/phpunit                    # Run all tests
./vendor/bin/phpunit --testsuite=Unit   # Run unit tests only
./vendor/bin/phpunit --testsuite=Feature # Run feature tests only
```

**Game-Specific Commands:**
```bash
php artisan game:tick                   # Runs game tick (hourly scheduled)
php artisan game:data:sync             # Syncs game data
php artisan dev:seed:realms --count=20 # Creates test realms for development
```

**Code Quality:**
```bash
php artisan ide-helper:generate        # Generate IDE helpers (auto-runs on composer update)
```

## Game Domain Structure

**Core Entities:**
- **User** - Player accounts with authentication
- **Round** - Game rounds with specific rules and timeframes  
- **Realm** - Groups of players (12-15 dominions) working together
- **Dominion** - Individual player's game state
- **Race** - Fantasy races with unique abilities and units

**Game Systems:**
- **Military** - Unit training, invasion mechanics (`/src/Services/Actions/`)
- **Magic** - Spell casting, mana management (`/src/Calculators/`)
- **Espionage** - Information gathering, black ops
- **Construction** - Building management and effects
- **Heroes** - Character progression system
- **Technology** - Research tree advancement
- **Wonders** - Realm-level collaborative objectives

## Database

- **MySQL/MariaDB** with extensive schema (120+ migrations)
- **Queue system** for timed actions and game events
- **Comprehensive relationships** between all game entities
- Use `php artisan migrate:fresh --seed` for clean database setup

## Testing Strategy

- **Unit tests** for calculators and core business logic
- **Feature tests** for game mechanics and user interactions  
- **HTTP tests** for controller endpoints
- Custom test traits for data creation in `/tests/Traits/`
- Always run tests before committing changes

## Key Files for Development

**Entry Points:**
- `/src/Application.php` - Custom Laravel application class
- `/app/routes/web.php` - Route definitions
- `/src/Http/Kernel.php` - Middleware configuration

**Core Models:**
- `/src/Models/Dominion.php` - Main game entity
- `/src/Models/User.php` - Player accounts
- `/src/Models/Realm.php` - Player groups

**Business Logic:**
- `/src/Services/` - All business logic services
- `/src/Calculators/` - Game mechanics calculations
- `/src/Helpers/` - Domain-specific utilities

## Code Conventions

- Follow **PSR-2** coding standards (StyleCI configured)
- Use **Service classes** for business logic, not controllers
- **Calculator classes** for complex game mechanics
- **Helper classes** for domain utilities
- Comprehensive **type hints** and **docblocks**
- Prefer **explicit over implicit** - clarity over brevity

### StyleCI

StyleCI checks every push against `.styleci.yml` (PSR-2 preset plus extra rules). No local fixer is installed, so write code that already passes. These are the rules that fail most often:

- **Imports in alphabetical order**: when you add a `use` statement, put it in sorted position (`HeroLoadoutOptions` before `HeroSkillLoadouts`, `MilitaryCalculator` before `PopulationCalculator`). Never append it to the end of the block.
- **No blank lines between imports or between trait `use` lines** in a class, even when a trait has a docblock.
- **One blank line between methods**: never zero, and never two or more blank lines anywhere.
- **No blank line right after a docblock**, and no empty docblocks.
- **Single quotes** for strings that need no interpolation or escapes.
- **Spaces around `.`** when concatenating (`'a' . $b`).
- **Short array syntax** (`[]`, never `array()`); short scalar casts (`(int)`, `(bool)`, never `(integer)`/`(boolean)`); lowercase casts.
- **No trailing whitespace**, and blank lines must be truly empty.
- `psr2_braces` is disabled, so closures may keep their newlines; all other PSR-2 brace and indentation rules still apply.

## Development Workflow

1. **Feature branches** from `develop` branch
2. Run `./vendor/bin/phpunit` before committing
3. Use `php artisan dev:seed:realms` to create test data
4. Game ticks run hourly - test time-based functionality carefully
5. Check both game mechanics and UI when making changes

## Special Considerations

- **Game state consistency** is critical - use database transactions
- **Real-time elements** - some actions are queued and processed hourly
- **Complex calculations** - many interconnected formulas in Calculators
- **Multiplayer dynamics** - changes affect entire realms/rounds
- **Game balance** - modifications to mechanics require careful testing

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application and its main Laravel ecosystems package & versions are below. You are an expert with them all. Ensure you abide by these specific packages & versions.

- php - 8.5.2
- laravel/framework (LARAVEL) - v12
- laravel/prompts (PROMPTS) - v0
- laravel/mcp (MCP) - v0
- laravel/sail (SAIL) - v1
- phpunit/phpunit (PHPUNIT) - v11

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

- Laravel Boost is an MCP server that comes with powerful tools designed specifically for this application. Use them.

## Artisan

- Use the `list-artisan-commands` tool when you need to call an Artisan command to double-check the available parameters.

## URLs

- Whenever you share a project URL with the user, you should use the `get-absolute-url` tool to ensure you're using the correct scheme, domain/IP, and port.

## Tinker / Debugging

- You should use the `tinker` tool when you need to execute PHP to debug code or query Eloquent models directly.
- Use the `database-query` tool when you only need to read from the database.
- Use the `database-schema` tool to inspect table structure before writing migrations or models.

## Reading Browser Logs With the `browser-logs` Tool

- You can read browser logs, errors, and exceptions using the `browser-logs` tool from Boost.
- Only recent browser logs will be useful - ignore old logs.

## Searching Documentation (Critically Important)

- Boost comes with a powerful `search-docs` tool you should use before trying other approaches when working with Laravel or Laravel ecosystem packages. This tool automatically passes a list of installed packages and their versions to the remote Boost API, so it returns only version-specific documentation for the user's circumstance. You should pass an array of packages to filter on if you know you need docs for particular packages.
- Search the documentation before making code changes to ensure we are taking the correct approach.
- Use multiple, broad, simple, topic-based queries at once. For example: `['rate limiting', 'routing rate limiting', 'routing']`. The most relevant results will be returned first.
- Do not add package names to queries; package information is already shared. For example, use `test resource table`, not `filament 4 test resource table`.

### Available Search Syntax

1. Simple Word Searches with auto-stemming - query=authentication - finds 'authenticate' and 'auth'.
2. Multiple Words (AND Logic) - query=rate limit - finds knowledge containing both "rate" AND "limit".
3. Quoted Phrases (Exact Position) - query="infinite scroll" - words must be adjacent and in that order.
4. Mixed Queries - query=middleware "rate limit" - "middleware" AND exact phrase "rate limit".
5. Multiple Queries - queries=["authentication", "middleware"] - ANY of these terms.

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.

## Constructors

- Use PHP 8 constructor property promotion in `__construct()`.
    - `public function __construct(public GitHub $github) { }`
- Do not allow empty `__construct()` methods with zero parameters unless the constructor is private.

## Type Declarations

- Always use explicit return type declarations for methods and functions.
- Use appropriate PHP type hints for method parameters.

<!-- Explicit Return Types and Method Params -->
```php
protected function isAccessible(User $user, ?string $path = null): bool
{
    ...
}
```

## Enums

- Typically, keys in an Enum should be TitleCase. For example: `FavoritePerson`, `BestLake`, `Monthly`.

## Comments

- Prefer PHPDoc blocks over inline comments. Never use comments within the code itself unless the logic is exceptionally complex.

## PHPDoc Blocks

- Add useful array shape type definitions when appropriate.

=== tests rules ===

# Test Enforcement

- Every change must be programmatically tested. Write a new test or update an existing test, then run the affected tests to make sure they pass.
- Run the minimum number of tests needed to ensure code quality and speed. Use `php artisan test --compact` with a specific filename or filter.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using the `list-artisan-commands` tool.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

## Database

- Always use proper Eloquent relationship methods with return type hints. Prefer relationship methods over raw queries or manual joins.
- Use Eloquent models and relationships before suggesting raw database queries.
- Avoid `DB::`; prefer `Model::query()`. Generate code that leverages Laravel's ORM capabilities rather than bypassing them.
- Generate code that prevents N+1 query problems by using eager loading.
- Use Laravel's query builder for very complex database operations.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `list-artisan-commands` to check the available options to `php artisan make:model`.

### APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## Controllers & Validation

- Always create Form Request classes for validation rather than inline validation in controllers. Include both validation rules and custom error messages.
- Check sibling Form Requests to see if the application uses array or string based validation rules.

## Authentication & Authorization

- Use Laravel's built-in authentication and authorization features (gates, policies, Sanctum, etc.).

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Queues

- Use queued jobs for time-consuming operations with the `ShouldQueue` interface.

## Configuration

- Use environment variables only in configuration files - never use the `env()` function directly outside of config files. Always use `config('app.name')`, not `env('APP_NAME')`.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

=== laravel/v12 rules ===

# Laravel 12

- CRITICAL: ALWAYS use `search-docs` tool for version-specific Laravel documentation and updated code examples.
- Since Laravel 11, Laravel has a new streamlined file structure which this project uses.

## Laravel 12 Structure

- In Laravel 12, middleware are no longer registered in `app/Http/Kernel.php`.
- Middleware are configured declaratively in `bootstrap/app.php` using `Application::configure()->withMiddleware()`.
- `bootstrap/app.php` is the file to register middleware, exceptions, and routing files.
- `bootstrap/providers.php` contains application specific service providers.
- The `app\Console\Kernel.php` file no longer exists; use `bootstrap/app.php` or `routes/console.php` for console configuration.
- Console commands in `app/Console/Commands/` are automatically available and do not require manual registration.

## Database

- When modifying a column, the migration must include all of the attributes that were previously defined on the column. Otherwise, they will be dropped and lost.
- Laravel 12 allows limiting eagerly loaded records natively, without external packages: `$query->latest()->limit(10);`.

### Models

- Casts can and likely should be set in a `casts()` method on a model rather than the `$casts` property. Follow existing conventions from other models.

=== phpunit/core rules ===

# PHPUnit

- This application uses PHPUnit for testing. All tests must be written as PHPUnit classes. Use `php artisan make:test --phpunit {name}` to create a new test.
- If you see a test using "Pest", convert it to PHPUnit.
- Every time a test has been updated, run that singular test.
- When the tests relating to your feature are passing, ask the user if they would like to also run the entire test suite to make sure everything is still passing.
- Tests should cover all happy paths, failure paths, and edge cases.
- You must not remove any tests or test files from the tests directory without approval. These are not temporary or helper files; these are core to the application.

## Running Tests

- Run the minimal number of tests, using an appropriate filter, before finalizing.
- To run all tests: `php artisan test --compact`.
- To run all tests in a file: `php artisan test --compact tests/Feature/ExampleTest.php`.
- To filter on a particular test name: `php artisan test --compact --filter=testName` (recommended after making a change to a related file).
</laravel-boost-guidelines>

## Deep Technical Reference

For detailed technical documentation derived from source code analysis, see `docs/claude/`:

**Important**: Do NOT read all of these files at the start of every session. Only read the specific file(s) relevant to the current task. When making changes to models, services, calculators, game systems, or architectural patterns during a session, update the relevant documentation file(s) below to keep them in sync with the codebase.

- **[ARCHITECTURE.md](docs/claude/ARCHITECTURE.md)** - Directory structure, request flow, key design patterns (action service pattern, raw+multiplier, perk system, queue system, history tracking), view architecture, data loading pipeline, scheduled tasks
- **[MODELS.md](docs/claude/MODELS.md)** - All 67 Eloquent models with relationships, scopes, key methods, casts. Entity relationship overview, perk system models, hero/combat models, raid models, communication models
- **[SERVICES.md](docs/claude/SERVICES.md)** - All 40+ service classes: 18 action services (with validation rules), domain services (TickService, QueueService, GovernmentService, etc.), top-level services (RealmAssignment, Notifications, etc.)
- **[CALCULATORS.md](docs/claude/CALCULATORS.md)** - All 23 calculator classes with dependency graph, public methods, key constants/formulas, production values, combat mechanics
- **[GAME_SYSTEMS.md](docs/claude/GAME_SYSTEMS.md)** - Tick system flow, queue processing, event/notification system, guard tiers, war lifecycle, protection, wonder tiers, raid structure, hero combat, realm assignment algorithm, AI/NPC system
- **[HERO_COMBAT.md](docs/claude/HERO_COMBAT.md)** - Hero battle engine (`src/HeroCombat`): turn pipeline, teams, effects/stacking/tags, hook reference, damage pipeline, persistence, replays, recipes for adding abilities/effects/encounters
- **[HERO_PROGRESSION_IDEAS.md](docs/claude/HERO_PROGRESSION_IDEAS.md)** - Hero progression design record: disciplines, forms, gear and their balance numbers, ideas set aside (Tactician AI, 2v2), key decisions and open follow-ups
- **[FRONTEND.md](docs/claude/FRONTEND.md)** - Frontend stack, Vite/Bootstrap 5 setup, build commands, asset pipeline, theme/skin details
