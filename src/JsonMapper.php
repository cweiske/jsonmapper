<?php
/**
 * Automatically map JSON structures into objects.
 *
 * @package JsonMapper
 * @author  Christian Weiske <cweiske@cweiske.de>
 * @license OSL-3.0 http://opensource.org/licenses/osl-3.0
 * @link    http://cweiske.de/
 */
class JsonMapper
{
    /**
     * PSR-3 compatible logger object
     *
     * @link http://www.php-fig.org/psr/psr-3/
     * @var  \Psr\Log\LoggerInterface|null
     * @see  setLogger()
     */
    protected $logger;

    /**
     * Throw an exception when JSON data contain a property
     * that is not defined in the PHP class
     */
    public bool $bExceptionOnUndefinedProperty = false;

    /**
     * Throw an exception if the JSON data miss a property
     * that is marked with @required in the PHP class
     */
    public bool $bExceptionOnMissingData = false;

    /**
     * If the types of map() parameters shall be checked.
     *
     * You have to disable it if you're using the json_decode "assoc" parameter.
     *
     *     json_decode($str, false)
     */
    public bool $bEnforceMapType = true;

    /**
     * Throw an exception when an object is expected but the JSON contains
     * a non-object type.
     */
    public bool $bStrictObjectTypeChecking = true;

    /**
     * Throw an exception, if null value is found
     * but the type of attribute does not allow nulls.
     */
    public bool $bStrictNullTypes = true;

    /**
     * Throw an exception if null value is found in an array
     * but the type of attribute does not allow nulls.
     */
    public bool $bStrictNullTypesInArrays = true;

    /**
     * Allow mapping of private and protected properties.
     */
    public bool $bIgnoreVisibility = false;

    /**
     * Remove attributes that were not passed in JSON,
     * to avoid confusion between them and NULL values.
     */
    public bool $bRemoveUndefinedAttributes = false;

    /**
     * Override class names that JsonMapper uses to create objects.
     * Useful when your setter methods accept abstract classes or interfaces.
     *
     * @var string[]
     */
    public array $classMap = [];

    /**
     * Define custom methods that are used to create objects.
     *
     * @var array<class-string, callable>
     */
    public array $classFactories = [];

    /**
     * Callback used when an undefined property is found.
     *
     * Works only when $bExceptionOnUndefinedProperty is disabled.
     *
     * Parameters to this function are:
     * 1. Object that is being filled
     * 2. Name of the unknown JSON property
     * 3. JSON value of the property
     *
     * @var callable
     */
    public $undefinedPropertyHandler = null;

    /**
     * Runtime cache for inspected classes. This is particularly effective if
     * mapArray() is called with a large number of objects
     *
     * @var array{
     *        0: bool,
     *        1: ReflectionMethod|ReflectionProperty|null,
     *        2: string|null,
     *        3: bool
     *      }[][]
     */
    protected array $arInspectedClasses = [];

    /**
     * Method to call on each object after deserialization is done.
     *
     * Is only called if it exists on the object.
     */
    public ?string $postMappingMethod = null;

    /**
     * Optional arguments that are passed to the post mapping method
     *
     * @var mixed[]
     */
    public array $postMappingMethodArguments = [];

    /**
     * Map data all data in $json into the given $object instance.
     *
     * @param object|mixed[]      $json   JSON object structure from json_decode()
     * @param object|class-string $object Object to map $json data into
     *
     * @return mixed Mapped object is returned.
     *
     * @template       T
     * @phpstan-param  class-string<T>|T $object
     * @phpstan-return T
     *
     * @see mapArray()
     */
    public function map($json, $object)
    {
        if ($this->bEnforceMapType && !is_object($json)) {
            throw new InvalidArgumentException(
                'JsonMapper::map() requires first argument to be an object'
                . ', ' . gettype($json) . ' given.'
            );
        }
        if (!is_object($object) && (!is_string($object) || !class_exists($object))) {
            throw new InvalidArgumentException(
                'JsonMapper::map() requires second argument to '
                . 'be an object or existing class name'
                . ', ' . gettype($object) . ' given.'
            );
        }

        if (is_string($object)) {
            $object = $this->createInstance($object);
        }

        $strClassName = get_class($object);
        $rc = new ReflectionClass($object);
        $strNs = $rc->getNamespaceName();
        $providedProperties = array();
        foreach ($json as $key => $jvalue) {
            $key = $this->getSafeName($key);
            $providedProperties[$key] = true;

            // Store the property inspection results so we don't have to do it
            // again for subsequent objects of the same type
            if (!isset($this->arInspectedClasses[$strClassName][$key])) {
                $this->arInspectedClasses[$strClassName][$key]
                    = $this->inspectProperty($rc, $key);
            }

            list($hasProperty, $accessor, $type, $isNullable)
                = $this->arInspectedClasses[$strClassName][$key];

            if (!$hasProperty) {
                if ($this->bExceptionOnUndefinedProperty) {
                    throw new JsonMapper_Exception(
                        'JSON property "' . $key . '" does not exist'
                        . ' in object of type ' . $strClassName
                    );
                } else if ($this->undefinedPropertyHandler !== null) {
                    $undefinedPropertyKey = call_user_func(
                        $this->undefinedPropertyHandler,
                        $object, $key, $jvalue
                    );

                    if (is_string($undefinedPropertyKey)) {
                        list($hasProperty, $accessor, $type, $isNullable)
                            = $this->inspectProperty($rc, $undefinedPropertyKey);
                    }
                } else {
                    $this->log(
                        'info',
                        'Property {property} does not exist in {class}',
                        array('property' => $key, 'class' => $strClassName)
                    );
                }

                if (!$hasProperty) {
                    continue;
                }
            }

            if ($accessor === null) {
                if ($this->bExceptionOnUndefinedProperty) {
                    throw new JsonMapper_Exception(
                        'JSON property "' . $key . '" has no public setter method'
                        . ' in object of type ' . $strClassName
                    );
                }
                $this->log(
                    'info',
                    'Property {property} has no public setter method in {class}',
                    array('property' => $key, 'class' => $strClassName)
                );
                continue;
            }

            if ($isNullable || !$this->bStrictNullTypes) {
                if ($jvalue === null) {
                    $this->setProperty($object, $accessor, null);
                    continue;
                }
                $type = $this->removeNullable($type);
            } else if ($jvalue === null) {
                throw new JsonMapper_Exception(
                    'JSON property "' . $key . '" in class "'
                    . $strClassName . '" must not be NULL'
                );
            }

            $type = $this->getFullNamespace($type, $strNs);
            $type = $this->getMappedType($type, $jvalue);

            if ($type === null || $type === 'mixed') {
                //no given type - simply set the json data
                $this->setProperty($object, $accessor, $jvalue);
                continue;
            } else if ($this->isObjectOfSameType($type, $jvalue)) {
                $this->setProperty($object, $accessor, $jvalue);
                continue;
            } else if ($this->isSimpleType($type)
                && !(is_array($jvalue) && $this->hasVariadicArrayType($accessor))
            ) {
                if ($this->isFlatType($type)
                    && !$this->isFlatType(gettype($jvalue))
                ) {
                    throw new JsonMapper_Exception(
                        'JSON property "' . $key . '" in class "'
                        . $strClassName . '" is of type ' . gettype($jvalue) . ' and'
                        . ' cannot be converted to ' . $type
                    );
                }
                $this->checkUnsupportedIntCasting(
                    $type, $jvalue, 'class "' . $strClassName . '"'
                );
                settype($jvalue, $type);
                $this->setProperty($object, $accessor, $jvalue);
                continue;
            }

            //FIXME: check if type exists, give detailed error message if not
            if ($type === '') {
                throw new JsonMapper_Exception(
                    'Empty type at property "'
                    . $strClassName . '::$' . $key . '"'
                );

            } else if (strpos(str_replace('|null', '', $type), '|')) {
                throw new JsonMapper_Exception(
                    'Cannot decide which of the union types shall be used: '
                    . $type
                );
            }

            $array = null;
            $subtype = null;
            if ($this->isArrayOfType($type)) {
                //array
                $array = array();
                $subtype = substr($type, 0, -2);
            } else if (substr($type, -1) == ']') {
                list($proptype, $subtype) = explode('[', substr($type, 0, -1));
                if ($proptype == 'array') {
                    $array = array();
                } else {
                    $array = $this->createInstance($proptype, false, $jvalue);
                }
            } else if (is_array($jvalue) && $this->hasVariadicArrayType($accessor)) {
                $array = array();
                $subtype = $type;
            } else {
                if (is_a($type, 'ArrayAccess', true)
                    && is_a($type, 'Traversable', true)
                ) {
                    $array = $this->createInstance($type, false, $jvalue);
                }
            }

            if ($array !== null) {
                if (!is_array($jvalue) && $this->isFlatType(gettype($jvalue))) {
                    throw new JsonMapper_Exception(
                        'JSON property "' . $key . '" must be an array, '
                        . gettype($jvalue) . ' given'
                    );
                }

                $subtypeNullable = $this->isNullable($subtype);
                $cleanSubtype = $this->removeNullable($subtype);
                $subtype = $this->getFullNamespace($cleanSubtype, $strNs);
                if ($subtypeNullable) {
                    $subtype = '?' . $subtype;
                }
                $child = $this->mapArray($jvalue, $array, $subtype, $key);

            } else if ($this->isFlatType(gettype($jvalue))) {
                //use constructor parameter if we have a class
                // but only a flat type (i.e. string, int)
                if ($this->bStrictObjectTypeChecking
                    && !is_subclass_of($type, \BackedEnum::class)
                    && !$this->getClassFactory($type)
                ) {
                    throw new JsonMapper_Exception(
                        'JSON property "' . $key . '" must be an object, '
                        . gettype($jvalue) . ' given'
                    );
                }
                $child = $this->createInstance($type, true, $jvalue);
            } else {
                $child = $this->createInstance($type, false, $jvalue);
                $this->map($jvalue, $child);
            }
            $this->setProperty($object, $accessor, $child);
        }

        if ($this->bExceptionOnMissingData) {
            $this->checkMissingData($providedProperties, $rc);
        }

        if ($this->bRemoveUndefinedAttributes) {
            $this->removeUndefinedAttributes($object, $providedProperties);
        }

        if ($this->postMappingMethod !== null
            && $rc->hasMethod($this->postMappingMethod)
        ) {
            $refDeserializePostMethod = $rc->getMethod(
                $this->postMappingMethod
            );
            $refDeserializePostMethod->invoke(
                $object, ...$this->postMappingMethodArguments
            );
        }

        return $object;
    }

    /**
     * Convert a type name to a fully namespaced type name.
     *
     * @param $type  Type name (simple type or class name)
     * @param $strNs Base namespace that gets prepended to the type name
     *
     * @return ?string Fully-qualified type name with namespace
     */
    protected function getFullNamespace(?string $type, string $strNs): ?string
    {
        if ($type === null || $type === '' || $type[0] === '\\' || $strNs === '') {
            return $type;
        }
        list($first) = explode('[', $type, 2);
        if ($this->isSimpleType($first)) {
            return $type;
        }

        //create a full qualified namespace
        return '\\' . $strNs . '\\' . $type;
    }

    /**
     * Check required properties exist in json
     *
     * @param mixed[] $providedProperties Array with json properties
     * @param         $rc                 Reflection class to check
     *
     * @throws JsonMapper_Exception
     */
    protected function checkMissingData(array $providedProperties, ReflectionClass $rc): void
    {
        foreach ($rc->getProperties() as $property) {
            $rprop = $rc->getProperty($property->name);
            $docblock = $rprop->getDocComment();
            $annotations = static::parseAnnotations($docblock);
            if (isset($annotations['required'])
                && !isset($providedProperties[$property->name])
            ) {
                throw new JsonMapper_Exception(
                    'Required property "' . $property->name . '" of class '
                    . $rc->getName()
                    . ' is missing in JSON data'
                );
            }
        }
    }

    /**
     * Remove attributes from object that were not passed in JSON data.
     *
     * This is to avoid confusion between those that were actually passed
     * as NULL, and those that weren't provided at all.
     *
     * @param         $object             Object to remove properties from
     * @param mixed[] $providedProperties Array with JSON properties
     */
    protected function removeUndefinedAttributes(object $object, array $providedProperties): void
    {
        foreach (get_object_vars($object) as $propertyName => $dummy) {
            if (!isset($providedProperties[$propertyName])) {
                unset($object->{$propertyName});
            }
        }
    }

    /**
     * Throws when casting an unrepresentable float to int, which emits E_WARNING in PHP 8.5+.
     *
     * @param string $type    The type of the property
     * @param mixed  $jvalue  The value of the property
     * @param string $context Human-readable target context for the error message
     *
     * @throws JsonMapper_Exception
     */
    protected function checkUnsupportedIntCasting(
        string $type, mixed $jvalue, string $context
    ): void {
        if (PHP_VERSION_ID < 80500) { // backwards compatibility for older PHP versions
            return;
        }
        // PHP 8.5: Casting an unrepresentable float to int emits E_WARNING
        // https://wiki.php.net/rfc/warnings-php-8-5
        if (($type === 'int' || $type === 'integer') && is_float($jvalue)) {
            if (!is_finite($jvalue)
                || $jvalue < PHP_INT_MIN
                || $jvalue >= -(float) PHP_INT_MIN
            ) {
                throw new JsonMapper_Exception(
                    'JSON property is of type float and cannot be converted to int'
                    . ' in ' . $context
                );
            }
        }
    }

    /**
     * Map an array
     *
     * @param mixed[]|object $json       JSON array structure from json_decode()
     * @param                $array      Array or ArrayObject that gets filled with
     *                                   data from $json
     * @param                $class      Class name for children objects.
     *                                   All children will get mapped onto this type.
     *                                   Supports class names and simple types
     *                                   like "string" and nullability "string|null".
     *                                   Pass "null" to not convert any values
     * @param                $parent_key Defines the key this array belongs to
     *                                   in order to aid debugging.
     *
     * @return mixed Mapped $array is returned
     */
    public function mapArray(
        array|object $json, mixed $array, ?string $class = null, string $parent_key = ''
    ): mixed {
        $isNullable = $this->isNullable($class);
        $class = $this->removeNullable($class);
        $originalClass = $class;

        foreach ($json as $key => $jvalue) {
            if ($jvalue === null && !$isNullable && $this->bStrictNullTypesInArrays) {
                throw new JsonMapper_Exception(
                    'JSON property'
                    . ' "' . ($parent_key ? $parent_key : '?') . '[' . $key . ']"'
                    . ' must not be NULL'
                );
            }

            $class = $this->getMappedType($originalClass, $jvalue);
            if ($class === null) {
                $array[$key] = $jvalue;
            } else if ($this->isArrayOfType($class)) {
                $array[$key] = $this->mapArray(
                    $jvalue,
                    array(),
                    substr($class, 0, -2)
                );
            } else if ($this->isFlatType(gettype($jvalue))) {
                //use constructor parameter if we have a class
                // but only a flat type (i.e. string, int)
                if ($jvalue === null) {
                    $array[$key] = null;
                } else {
                    if ($this->isSimpleType($class)) {
                        $this->checkUnsupportedIntCasting(
                            $class,
                            $jvalue,
                            'property "' . ($parent_key ? $parent_key : '?') . '[' . $key . ']"'
                        );
                        settype($jvalue, $class);
                        $array[$key] = $jvalue;
                    } else if ($this->bStrictObjectTypeChecking
                        && !is_subclass_of($class, \BackedEnum::class)
                        && !$this->getClassFactory($class)
                    ) {
                        throw new JsonMapper_Exception(
                            'JSON property'
                            . ' "' . ($parent_key ? $parent_key : '?') . '[' . $key . ']"'
                            . ' must be an object, ' . gettype($jvalue) . ' given'
                        );
                    } else {
                        $array[$key] = $this->createInstance(
                            $class, true, $jvalue
                        );
                    }
                }
            } else if ($this->isFlatType($class)) {
                throw new JsonMapper_Exception(
                    'JSON property "' . ($parent_key ? $parent_key : '?') . '"'
                    . ' is an array of type "' . $class . '"'
                    . ' but contained a value of type'
                    . ' "' . gettype($jvalue) . '"'
                );
            } else if (is_a($class, 'ArrayObject', true)) {
                $array[$key] = $this->mapArray(
                    $jvalue,
                    $this->createInstance($class)
                );
            } else {
                $array[$key] = $this->map(
                    $jvalue, $this->createInstance($class, false, $jvalue)
                );
            }
        }
        return $array;
    }

    /**
     * Try to find out if a property exists in a given class.
     * Checks property first, falls back to setter method.
     *
     * @param $rc   Reflection class to check
     * @param $name Property name
     *
     * @return array{
     *           0: bool,
     *           1: ReflectionMethod|ReflectionProperty|null,
     *           2: string|null,
     *           3: bool
     *         }
     *               First value: if the property exists
     *               Second value: the accessor to use (
     *                 ReflectionMethod or ReflectionProperty, or null)
     *               Third value: type of the property
     *               Fourth value: if the property is nullable
     */
    protected function inspectProperty(ReflectionClass $rc, string $name): array
    {
        //try setter method first
        $setter = 'set' . $this->getCamelCaseName($name);

        if ($rc->hasMethod($setter)) {
            $rmeth = $rc->getMethod($setter);
            if ($rmeth->isPublic() || $this->bIgnoreVisibility) {
                $isNullable = false;
                $rparams = $rmeth->getParameters();
                if (count($rparams) > 0) {
                    $isNullable = $rparams[0]->allowsNull();
                    $ptype      = $rparams[0]->getType();
                    if ($ptype !== null) {
                        $typeName = $this->stringifyReflectionType($ptype);
                        //allow overriding an "array" type hint
                        // with a more specific class in the docblock
                        if ($typeName !== 'array') {
                            return array(
                                true, $rmeth,
                                $typeName,
                                $isNullable,
                            );
                        }
                    }
                }

                $docblock    = $rmeth->getDocComment();
                $annotations = static::parseAnnotations($docblock);

                if (!isset($annotations['param'][0])) {
                    return array(true, $rmeth, null, $isNullable);
                }
                list($type) = explode(' ', trim($annotations['param'][0]));
                return array(true, $rmeth, $type, $this->isNullable($type));
            }
        }

        //now try to set the property directly
        //we have to look it up in the class hierarchy
        $class = $rc;
        $rprop = null;
        do {
            if ($class->hasProperty($name)) {
                $rprop = $class->getProperty($name);
            }
        } while ($rprop === null && $class = $class->getParentClass());

        if ($rprop === null) {
            //case-insensitive property matching
            foreach ($rc->getProperties() as $p) {
                if ((strcasecmp($p->name, $name) === 0)) {
                    $rprop = $p;
                    $class = $rc;
                    break;
                }
            }
        }
        if ($rprop !== null) {
            if ($rprop->isPublic() || $this->bIgnoreVisibility) {
                $docblock = $rprop->getDocComment();
                if ($docblock === false && $class->hasMethod('__construct')) {
                    $docblock = $class->getMethod('__construct')->getDocComment();
                }
                $annotations = static::parseAnnotations($docblock);

                if (!isset($annotations['var'][0])) {
                    if ($rprop->hasType() && isset($annotations['param'])) {
                        foreach ($annotations['param'] as $param) {
                            if (strpos($param . ' ', '$' . $rprop->getName() . ' ') !== false
                                || strpos($param . "\t", '$' . $rprop->getName() . "\t") !== false
                            ) {
                                list($type) = explode(' ', $param);
                                return array(
                                    true, $rprop, $type, $this->isNullable($type)
                                );
                            }
                        }
                    }

                    // If there is no annotations (higher priority) inspect
                    // if there's a scalar type being defined
                    if ($rprop->hasType()) {
                        $rPropType = $rprop->getType();
                        $propTypeName = $this->stringifyReflectionType($rPropType);
                        if ($this->isSimpleType($propTypeName)) {
                            return array(
                                true,
                                $rprop,
                                $propTypeName,
                                $rPropType->allowsNull()
                            );
                        }

                        return array(
                            true,
                            $rprop,
                            '\\' . ltrim($propTypeName, '\\'),
                            $rPropType->allowsNull()
                        );
                    }

                    return array(true, $rprop, null, false);
                }

                //support "@var type description"
                list($type) = explode(' ', $annotations['var'][0]);

                return array(true, $rprop, $type, $this->isNullable($type));
            } else {
                //no setter, private property
                return array(true, null, null, false);
            }
        }

        //no setter, no property
        return array(false, null, null, false);
    }

    /**
     * Removes - and _ and makes the next letter uppercase
     *
     * @param $name Property name
     *
     * @return string CamelCasedVariableName
     */
    protected function getCamelCaseName(string $name): string
    {
        return str_replace(
            ' ', '', ucwords(str_replace(array('_', '-'), ' ', $name))
        );
    }

    /**
     * Since hyphens cannot be used in variables we have to uppercase them.
     *
     * Technically you may use them, but they are awkward to access.
     *
     * @param $name Property name
     *
     * @return string Name without hyphen
     */
    protected function getSafeName(string $name): string
    {
        if (strpos($name, '-') !== false) {
            $name = $this->getCamelCaseName($name);
        }

        return $name;
    }

    /**
     * Set a property on a given object to a given value.
     *
     * Checks if the setter or the property are public are made before
     * calling this method.
     *
     * @param $object   Object to set property on
     * @param $accessor ReflectionMethod or ReflectionProperty
     * @param $value    Value of property
     */
    protected function setProperty(
        object $object, ReflectionMethod|ReflectionProperty $accessor, mixed $value
    ): void {
        if ($accessor instanceof ReflectionProperty) {
            $accessor->setValue($object, $value);
        } else if (is_array($value) && $this->hasVariadicArrayType($accessor)) {
            $accessor->invoke($object, ...$value);
        } else {
            //setter method
            $accessor->invoke($object, $value);
        }
    }

    /**
     * Create a new object of the given type.
     *
     * This method exists to be overwritten in child classes,
     * so you can do dependency injection or so.
     *
     * @param $class        Class name to instantiate
     * @param $useParameter Pass $parameter to the constructor or not
     * @param $jvalue       Constructor parameter (the json value)
     *
     * @return object Freshly created object
     */
    protected function createInstance(
        string $class, bool $useParameter = false, mixed $jvalue = null
    ): object {
        $factory = $this->getClassFactory($class);

        if ($useParameter) {
            if ($factory) {
                return $factory($jvalue);
            }
            if (is_subclass_of($class, \BackedEnum::class)) {
                try {
                    return $class::from($jvalue);
                } catch (\TypeError | \ValueError $e) {
                    throw new JsonMapper_Exception(
                        'Invalid value ' . var_export($jvalue, true)
                        . ' for enum ' . $class,
                        $e->getCode(),
                        $e
                    );
                }
            }

            return new $class($jvalue);

        } else {
            if ($factory) {
                return $factory();
            }

            $reflectClass = new ReflectionClass($class);
            $constructor  = $reflectClass->getConstructor();
            if ($constructor === null
                || $constructor->getNumberOfRequiredParameters() > 0
            ) {
                return $reflectClass->newInstanceWithoutConstructor();
            }
            return $reflectClass->newInstance();
        }
    }

    /**
     * Get the mapped class/type name for this class.
     * Returns the incoming classname if not mapped.
     *
     * Lets you override class names via the $classMap property.
     *
     * @param $type   Type name to map
     * @param $jvalue Constructor parameter (the json value)
     *
     * @return ?string The mapped type/class name
     */
    protected function getMappedType(?string $type, mixed $jvalue = null): ?string
    {
        if (isset($this->classMap[$type ?? ''])) {
            $target = $this->classMap[$type];
        } else if (is_string($type) && $type !== '' && $type[0] == '\\'
            && isset($this->classMap[substr($type, 1)])
        ) {
            $target = $this->classMap[substr($type, 1)];
        } else {
            $target = null;
        }

        if ($target) {
            if (is_callable($target)) {
                $type = $target($type, $jvalue);
            } else {
                $type = $target;
            }
        }
        return $type;
    }

    /**
     * Get the constructor function for a class
     *
     * Lets you override constructors via the $classFactories property.
     *
     * @param $class Class name to get constructor for
     *
     * @return ?callable Constructor for the class
     */
    protected function getClassFactory(string $class): ?callable
    {
        if (isset($this->classFactories[$class])) {
            return $this->classFactories[$class];

        } else if ($class !== '' && $class[0] == '\\'
            && isset($this->classFactories[substr($class, 1)])
        ) {
            return $this->classFactories[substr($class, 1)];
        }

        return null;
    }

    /**
     * Checks if the given type is a "simple type"
     *
     * @param $type type name from gettype()
     *
     * @return bool True if it is a simple PHP type
     *
     * @see isFlatType()
     */
    protected function isSimpleType(string $type): bool
    {
        return $type == 'string'
            || $type == 'boolean' || $type == 'bool'
            || $type == 'integer' || $type == 'int'
            || $type == 'double' || $type == 'float'
            || $type == 'array' || $type == 'object'
            || $type === 'mixed';
    }

    /**
     * Checks if the object is of this type or has this type as one of its parents
     *
     * @param $type  class name of type being required
     * @param $value Some PHP value to be tested
     *
     * @return bool True if $object has type of $type
     */
    protected function isObjectOfSameType(string $type, mixed $value): bool
    {
        if (is_object($value) === false) {
            return false;
        }

        return is_a($value, $type);
    }

    /**
     * Checks if the given type is a type that is not nested
     * (simple type except array, object and mixed)
     *
     * @param $type type name from gettype()
     *
     * @return bool True if it is a non-nested PHP type
     *
     * @see isSimpleType()
     */
    protected function isFlatType(string $type): bool
    {
        return $type == 'NULL'
            || $type == 'string'
            || $type == 'boolean' || $type == 'bool'
            || $type == 'integer' || $type == 'int'
            || $type == 'double' || $type == 'float';
    }

    /**
     * Returns true if type is an array of elements
     * (bracket notation)
     *
     * @param $strType Type to be matched
     */
    protected function isArrayOfType(string $strType): bool
    {
        return substr($strType, -2) === '[]';
    }

    /**
     * Returns true if accessor is a method and has only one parameter
     * which is variadic ("...$args").
     *
     * @param $accessor Accessor to set value
     */
    protected function hasVariadicArrayType(
        ReflectionMethod|ReflectionProperty|null $accessor
    ): bool {
        if (!$accessor instanceof ReflectionMethod) {
            return false;
        }

        $parameters = $accessor->getParameters();

        if (count($parameters) !== 1) {
            return false;
        }

        $parameter = $parameters[0];

        return $parameter->isVariadic();
    }

    /**
     * Checks if the given type is nullable
     *
     * @param $type type name from the phpdoc param
     *
     * @return bool True if it is nullable
     */
    protected function isNullable(?string $type): bool
    {
        return stripos('|' . $type . '|', '|null|') !== false
            || strpos('|' . $type, '|?') !== false;
    }

    /**
     * Remove the 'null' section of a type
     *
     * @param $type type name from the phpdoc param
     *
     * @return ?string The new type value
     */
    protected function removeNullable(?string $type): ?string
    {
        if ($type === null) {
            return null;
        }
        return substr(
            str_ireplace(['|null|', '|?'], '|', '|' . $type . '|'),
            1, -1
        );
    }

    /**
     * Get a string representation of the reflection type.
     * Required because named, union and intersection types need to be handled.
     *
     * @param $type Native PHP type
     *
     * @return string "foo|bar"
     */
    protected function stringifyReflectionType(ReflectionType $type): string
    {
        if ($type instanceof ReflectionNamedType) {
            return ($type->isBuiltin() ? '' : '\\') . $type->getName();
        }

        return implode(
            '|',
            array_map(
                function (ReflectionNamedType $type) {
                    return ($type->isBuiltin() ? '' : '\\') . $type->getName();
                },
                /* @phpstan-ignore method.notFound */
                $type->getTypes()
            )
        );
    }

    /**
     * Copied from PHPUnit 3.7.29, Util/Test.php
     *
     * @param $docblock Full method docblock
     *
     * @return string[][] Array of arrays.
     *               Key is the "@"-name like "param",
     *               each value is an array of the rest of the @-lines
     */
    protected static function parseAnnotations(string $docblock): array
    {
        $annotations = array();
        // Strip away the docblock header and footer
        // to ease parsing of one line annotations
        $docblock = substr($docblock, 3, -2);

        $re = '/@(?P<name>[A-Za-z_-]+)(?:[ \t]+(?P<value>.*?))?[ \t]*\r?$/m';
        if (preg_match_all($re, $docblock, $matches)) {
            $numMatches = count($matches[0]);

            for ($i = 0; $i < $numMatches; ++$i) {
                $annotations[$matches['name'][$i]][] = $matches['value'][$i];
            }
        }

        return $annotations;
    }

    /**
     * Log a message to the $logger object
     *
     * @param         $level   Logging level
     * @param         $message Text to log
     * @param mixed[] $context Additional information
     */
    protected function log(string $level, string $message, array $context = []): void
    {
        if ($this->logger) {
            $this->logger->log($level, $message, $context);
        }
    }

    /**
     * Sets a logger instance on the object
     *
     * @param \Psr\Log\LoggerInterface $logger PSR-3 compatible logger object
     */
    public function setLogger($logger): void
    {
        $this->logger = $logger;
    }
}
?>
