# Laravel Workflow Engine

Development workspace for a versioned, graph-based workflow engine for
Laravel.

| Path | Contents |
|---|---|
| [`packages/laravel-workflow`](packages/laravel-workflow) | The Laravel package: [README](packages/laravel-workflow/README.md) and [changelog](packages/laravel-workflow/CHANGELOG.md) |
| [`docs`](docs) | Architecture, decisions (ADRs) and domain model |

Status: **alpha (v0.1)**. The React designer and frontend packages are
planned but not started.

## Development

```bash
composer install
composer test           # Pest
composer analyse        # PHPStan level 8
composer format:check   # Pint
```

## License

MIT
