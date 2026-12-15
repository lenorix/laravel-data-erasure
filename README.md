# Data erasure for Laravel PHP

[![Latest Version on Packagist](https://img.shields.io/packagist/v/lenorix/laravel-data-erasure.svg?style=flat-square)](https://packagist.org/packages/lenorix/laravel-data-erasure)
[![GitHub Tests Action Status](https://github.com/spatie/package-laravel-data-erasure-laravel/actions/workflows/run-tests.yml/badge.svg)](https://github.com/lenorix/laravel-data-erasure/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub Code Style Action Status](https://github.com/spatie/package-laravel-data-erasure-laravel/actions/workflows/fix-php-code-style-issues.yml/badge.svg)](https://github.com/lenorix/laravel-data-erasure/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/lenorix/laravel-data-erasure.svg?style=flat-square)](https://packagist.org/packages/lenorix/laravel-data-erasure)

Support for data deletion, custom anonymization and persistent JSONL journals. Automatic erasure replay after backup restoration. Designed to help comply with GDPR, LGPD, CCPA/CPRA, PIPL, APPI and PDPA.

## Support us

[<img src="https://spatie.be/github-ad-image/laravel-data-erasure.jpg" width="419px" />](https://spatie.be/github-ad-click/laravel-data-erasure)

We invest a lot of resources into creating [best in class open source packages](https://spatie.be/open-source). You can support us by [buying one of our paid products](https://spatie.be/open-source/support-us).

We highly appreciate you sending us a postcard from your hometown, mentioning which of our package(s) you are using. You'll find our address on [our contact page](https://spatie.be/about-us). We publish all received postcards on [our virtual postcard wall](https://spatie.be/open-source/postcards).

## Installation

You can install the package via composer:

```bash
composer require lenorix/laravel-data-erasure
```

You can publish and run the migrations with:

```bash
php artisan vendor:publish --tag="laravel-data-erasure-migrations"
php artisan migrate
```

You can publish the config file with:

```bash
php artisan vendor:publish --tag="laravel-data-erasure-config"
```

This is the contents of the published config file:

```php
return [
];
```

Optionally, you can publish the views using

```bash
php artisan vendor:publish --tag="laravel-data-erasure-views"
```

## Usage

```php
$laravelDataErasure = new Lenorix\LaravelDataErasure();
echo $laravelDataErasure->echoPhrase('Hello, Lenorix!');
```

## Testing

```bash
composer test
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security Vulnerabilities

Please review [our security policy](../../security/policy) on how to report security vulnerabilities.

## Credits

- [Jesus Hernandez](https://github.com/lenorix)
- [All Contributors](../../contributors)

## License

This project is released into the public domain under [The Unlicense](LICENSE.md).
