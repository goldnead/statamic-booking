<?php

// Explicitly load each side in its own PHP process to keep identical names apart.
$autoload = require __DIR__.'/../../vendor/autoload.php';
$autoload->unregister();
spl_autoload_register(static function (string $class) use ($autoload): void {
    if (! str_starts_with($class, 'Goldnead\\Coaching\\')) {
        $autoload->loadClass($class);
    }
});
[, $path] = $argv;
$prefix = 'Goldnead\\Coaching\\';

if (is_file($path)) {
    require $path;
    $classes = array_filter(
        [...get_declared_classes(), ...get_declared_interfaces()],
        static fn (string $class): bool => str_starts_with($class, $prefix),
    );
} else {
    spl_autoload_register(static function (string $class) use ($path, $prefix): void {
        if (str_starts_with($class, $prefix)) {
            require $path.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        }
    });
    $classes = array_slice($argv, 2);
}

$signatures = [];
foreach ($classes as $class) {
    $reflection = new ReflectionClass($class);
    $methods = [];
    foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED) as $method) {
        if ($method->getDeclaringClass()->getName() !== $class) {
            continue;
        }

        $methods[$method->getName()] = [
            $method->isPublic(),
            $method->isStatic(),
            $method->isAbstract(),
            (string) $method->getReturnType(),
            array_map(static fn (ReflectionParameter $parameter): array => [
                $parameter->getName(),
                (string) $parameter->getType(),
                $parameter->isPassedByReference(),
                $parameter->isVariadic(),
                $parameter->isDefaultValueAvailable(),
                $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
            ], $method->getParameters()),
        ];
    }
    $properties = [];
    foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
        if ($property->getDeclaringClass()->getName() === $class) {
            $properties[$property->getName()] = [(string) $property->getType(), $property->isReadOnly(), $property->isStatic()];
        }
    }
    $constants = $reflection->getConstants();
    ksort($methods);
    ksort($properties);
    ksort($constants);
    $signatures[$class] = [
        'methods' => $methods,
        'properties' => $properties,
        'constants' => $constants,
    ];
}

echo json_encode($signatures, JSON_THROW_ON_ERROR);
