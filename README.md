# TwigCodeCoverage

`MageLens\TwigCodeCoverage\TemplateParser` accepts the application's configured `Twig\Environment`. Pass a `Twig\Source` containing the original template code, logical name and file path.

```php
$parser = new MageLens\TwigCodeCoverage\TemplateParser($twig);
$result = $parser->parse(new Twig\Source($code, $templateName, $path));
```

The result includes the path, a SHA-256 fingerprint of the original bytes and source-ordered units with a kind and a one-based starting line. Text contributes one unit per nonblank source line. A template can have multiple units on a line. Twig syntax errors propagate as `Twig\Error\SyntaxError` with the source context and error line.

Run the parser fixtures with `composer install` followed by `composer test`.
