<?php

namespace App\Core;

/**
 * 简单的依赖注入容器
 */
class Container
{
    private array $bindings = [];
    private array $instances = [];

    /**
     * 绑定服务
     * @param string $abstract 接口或类名
     * @param mixed $concrete 实现类名或闭包
     */
    public function bind(string $abstract, $concrete = null)
    {
        if ($concrete === null) {
            $concrete = $abstract;
        }
        $this->bindings[$abstract] = $concrete;
    }

    /**
     * 绑定单例服务
     */
    public function singleton(string $abstract, $concrete = null)
    {
        $this->bind($abstract, function ($container) use ($concrete, $abstract) {
            static $object;
            if ($object === null) {
                if ($concrete instanceof \Closure) {
                    $object = $concrete($container);
                } else {
                    $object = $container->build($concrete ?? $abstract);
                }
            }
            return $object;
        });
    }

    /**
     * 解析服务
     */
    public function make(string $abstract)
    {
        if (isset($this->instances[$abstract])) {
            return $this->instances[$abstract];
        }

        $concrete = $this->bindings[$abstract] ?? $abstract;

        if ($concrete instanceof \Closure) {
            $object = $concrete($this);
        } else {
            $object = $this->build($concrete);
        }

        // 如果绑定的是单例（通过闭包实现的），这里缓存一下也没关系，
        // 但上面的 singleton 实现已经处理了静态变量。
        // 为了简单起见，这里暂不处理复杂的单例逻辑，依赖 singleton 的闭包实现。
        
        return $object;
    }

    /**
     * 自动构建类及其依赖
     */
    public function build(string $concrete)
    {
        try {
            $reflector = new \ReflectionClass($concrete);
        } catch (\ReflectionException $e) {
            throw new \Exception("Class {$concrete} not found", 0, $e);
        }

        if (!$reflector->isInstantiable()) {
            throw new \Exception("Class {$concrete} is not instantiable");
        }

        $constructor = $reflector->getConstructor();

        if (is_null($constructor)) {
            return new $concrete;
        }

        $dependencies = $constructor->getParameters();
        $instances = $this->resolveDependencies($dependencies);

        return $reflector->newInstanceArgs($instances);
    }

    /**
     * 解析依赖参数
     */
    private function resolveDependencies(array $dependencies)
    {
        $results = [];

        foreach ($dependencies as $dependency) {
            $type = $dependency->getType();

            if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                if ($dependency->isDefaultValueAvailable()) {
                    $results[] = $dependency->getDefaultValue();
                } else {
                    // 无法解析基础类型参数，暂不支持
                    throw new \Exception("Unresolvable dependency: " . $dependency->getName());
                }
            } else {
                if ($type->allowsNull() && $dependency->isDefaultValueAvailable()) {
                    $results[] = $dependency->getDefaultValue();
                    continue;
                }

                $results[] = $this->make($type->getName());
            }
        }

        return $results;
    }
}
