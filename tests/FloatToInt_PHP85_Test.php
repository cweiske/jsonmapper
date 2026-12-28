<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class FloatToInt_PHP85_Test extends TestCase
{

    public function testIncompatibleIntFloatMap()
    {
        if (PHP_VERSION_ID < 80500) {
            $this->markTestSkipped('This test is only relevant for PHP 8.5+');
        }
        $jm = new JsonMapper();
        $jm->bExceptionOnMissingData = true;
		$jm->bStrictObjectTypeChecking = true;
		$jm->bEnforceMapType = false;
        $obj = new JsonMapperTest_PHP85FloatToInt();
        $this->expectException(\JsonMapper_Exception::class);
        $this->expectExceptionMessage('JSON property is of type float and cannot be converted to int in class "JsonMapperTest_PHP85FloatToInt"');
        $data = $jm->map(json_decode(json_encode(["intProperty" => 1.0E+300])), $obj);
    }
}
