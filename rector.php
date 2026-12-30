<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Equal\UseIdenticalOverEqualWithSameTypeRector;
use Rector\CodeQuality\Rector\Expression\InlineIfToExplicitIfRector;
use Rector\CodeQuality\Rector\If_\ArrayExplicitBoolCompareRector;
use Rector\CodeQuality\Rector\If_\ExplicitNullableObjectInstanceRector;
use Rector\CodingStyle\Rector\String_\SimplifyQuoteEscapeRector;
use Rector\CodingStyle\Rector\String_\UseClassKeywordForClassNameResolutionRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPromotedPropertyRector;
use Rector\DeadCode\Rector\If_\RemoveAlwaysTrueIfConditionRector;
use Rector\EarlyReturn\Rector\If_\RemoveAlwaysElseRector;
use Rector\Instanceof_\Rector\Ternary\FlipNegatedTernaryInstanceofRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\YieldDataProviderRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\FlipAssertRector;
use Rector\PHPUnit\PHPUnit100\Rector\Class_\ParentTestClassConstructorRector;
use Rector\TypeDeclaration\Rector\ClassMethod\BoolReturnTypeFromBooleanConstReturnsRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictConstantReturnRector;
use Rector\TypeDeclaration\Rector\ClassMethod\StrictArrayParamDimFetchRector;
use Rector\TypeDeclaration\Rector\StmtsAwareInterface\SafeDeclareStrictTypesRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/app',
        __DIR__ . '/tests',
    ])
    ->withPhpSets()
    ->withPreparedSets(deadCode: true, codingStyle: true, codeQuality: true, typeDeclarations: true, typeDeclarationDocblocks: true, privatization: true, phpunitCodeQuality: true)
    ->withComposerBased(phpunit: true)
    ->withRules([
        SafeDeclareStrictTypesRector::class,
        ArrayExplicitBoolCompareRector::class,
        UseIdenticalOverEqualWithSameTypeRector::class,
        InlineIfToExplicitIfRector::class,
        SimplifyQuoteEscapeRector::class,
        RemoveAlwaysElseRector::class,
        ExplicitNullableObjectInstanceRector::class,
        FlipNegatedTernaryInstanceofRector::class,
    ])
    ->withSkip([
        // arrays are easier to read in data providers
        YieldDataProviderRector::class,
        // the constant is the tested value here, not the expected one
        FlipAssertRector::class => [
            __DIR__ . '/tests/Libraries/CI3SecretConverterTest.php',
        ],
        // PHPUnit passes the test method name to the constructor
        ParentTestClassConstructorRector::class => [
            __DIR__ . '/tests/Models/Reports/*_test.php',
        ],
        // language files keep single quotes, see AGENTS.md
        SimplifyQuoteEscapeRector::class => [
            __DIR__ . '/app/Language/*',
            __DIR__ . '/app/Plugins/*/Language/*',
        ],
        // route handlers need the leading backslash, ::class drops it
        StringClassNameToClassConstantRector::class => [
            __DIR__ . '/app/Plugins/*/Config/Routes.php',
        ],
        UseClassKeywordForClassNameResolutionRector::class => [
            __DIR__ . '/app/Plugins/*/Config/Routes.php',
        ],
        // PluginManager passes the same arguments to every migration
        RemoveUnusedPromotedPropertyRector::class => [
            __DIR__ . '/app/Plugins/*/Migrations/*',
            __DIR__ . '/tests/Support/*/Migrations/*',
        ],
        // $line is a cart key, reused as a reference to the cart item
        StrictArrayParamDimFetchRector::class => [
            __DIR__ . '/app/Libraries/Receiving_lib.php',
        ],
        // CI_DEBUG value depends on the environment
        RemoveAlwaysTrueIfConditionRector::class => [
            __DIR__ . '/app/Config/Events.php',
        ],
        // child controllers return string or response
        BoolReturnTypeFromBooleanConstReturnsRector::class => [
            __DIR__ . '/app/Controllers/Secure_Controller.php',
        ],
        ReturnTypeFromStrictConstantReturnRector::class => [
            __DIR__ . '/app/Controllers/Secure_Controller.php',
        ],
        // handled in own pull-request
        ArrayExplicitBoolCompareRector::class,
    ]);
