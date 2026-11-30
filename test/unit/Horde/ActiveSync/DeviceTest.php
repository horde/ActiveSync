<?php

/*
 * Unit tests for Horde_ActiveSync_Device
 *
 * @author Michael J. Rubinsky <mrubinsk@horde.org>
 * @category Horde
 * @package ActiveSync
 */

namespace Horde\ActiveSync;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Horde_ActiveSync_Device;
use Horde_Date;
use Horde_String;

#[CoversNothing]
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class DeviceTest extends TestCase
{
    public function testDeviceDetection()
    {
        // // iOS
        $state = $this->getMockBuilder('Horde_ActiveSync_State_Base')->disableOriginalConstructor()->getMock();
        $fixture = [
            'deviceType' => 'iPod',
            'userAgent' => 'Apple-iPod5C1/1102.55400001',
            'properties' => [Horde_ActiveSync_Device::OS => 'iOS 7.0.4'],
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $this->assertEquals(7, $device->getMajorVersion());
        $this->assertEquals(0, $device->getMinorVersion());
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_IPOD, Horde_String::lower($device->deviceType));
        $this->assertEquals(0, $device->multiplex);

        $fixture = [
            'deviceType' => 'iPhone',
            'userAgent' => 'Apple-iPhone6C1/1104.201',
            'properties' => [
                Horde_ActiveSync_Device::OS => 'iOS 26.0',
                Horde_ActiveSync_Device::MULTIPLEX => Horde_ActiveSync_Device::MULTIPLEX_NOTES,
            ],
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $this->assertEquals(0, $device->multiplex);

        $fixture = [
            'deviceType' => 'iPhone',
            'userAgent' => 'iOS/1002.329',
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $this->assertEquals(6, $device->getMajorVersion());
        $this->assertEquals(1, $device->getMinorVersion());
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_IPHONE, Horde_String::lower($device->deviceType));
        $this->assertEquals(0, $device->multiplex);
        $this->assertEquals(false, $device->hasQuirk(Horde_ActiveSync_Device::QUIRK_NEEDS_SUPPORTED_PICTURE_TAG));

        $fixture = [
            'deviceType' => 'iPod',
            'userAgent' => 'Apple-iPod2C1/803.148',
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $this->assertEquals(4, $device->getMajorVersion());
        $this->assertEquals(2, $device->getMinorVersion());
        $this->assertEquals(true, $device->hasQuirk(Horde_ActiveSync_Device::QUIRK_NEEDS_SUPPORTED_PICTURE_TAG));

        $fixture = [
            'deviceType' => 'iPad',
            'userAgent' => 'Apple-iPad3C6/1202.435',
            'properties' => [Horde_ActiveSync_Device::OS => 'iOS 8.1.1'],
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $this->assertEquals(8, $device->getMajorVersion());
        $this->assertEquals(1, $device->getMinorVersion());
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_IPAD, Horde_String::lower($device->deviceType));
        $this->assertEquals(0, $device->multiplex);

        $fixture = [
            'deviceType' => 'iPad',
            'userAgent' => 'Apple-iPad4C5/1206.69',
            'properties' => [Horde_ActiveSync_Device::OS => 'iOS 8.3 12F69'],
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $this->assertEquals(8, $device->getMajorVersion());
        $this->assertEquals(3, $device->getMinorVersion());
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_IPAD, Horde_String::lower($device->deviceType));
        $this->assertEquals(0, $device->multiplex);

        $fixture = [
            'deviceType' => 'iPhone',
            'userAgent' => 'Apple-iPhone6C1/1104.201',
            'properties' => [Horde_ActiveSync_Device::OS => 'iOS 9.0.2 13A452'],
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $this->assertEquals(9, $device->getMajorVersion());
        $this->assertEquals(0, $device->getMinorVersion());
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_IPHONE, Horde_String::lower($device->deviceType));
        $this->assertEquals(0, $device->multiplex);


        // Old Android.
        $fixture = [
            'userAgent' => 'Android/0.3',
            'deviceType' => 'Android'];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $this->assertEquals(0, $device->getMajorVersion());
        $this->assertEquals(3, $device->getMinorVersion());
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_ANDROID, Horde_String::lower($device->deviceType));
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_ANDROID, Horde_String::lower($device->clientType));
        $this->assertEquals(Horde_ActiveSync_Device::MULTIPLEX_CONTACTS
                    | Horde_ActiveSync_Device::MULTIPLEX_CALENDAR
                    | Horde_ActiveSync_Device::MULTIPLEX_NOTES
                    | Horde_ActiveSync_Device::MULTIPLEX_TASKS, $device->multiplex);

        // Touchdown client on Android.
        $fixture = [
            'userAgent' => 'TouchDown(MSRPC)/7.1.0005',
            'deviceType' => 'Android'];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $this->assertEquals(7, $device->getMajorVersion());
        $this->assertEquals(1, $device->getMinorVersion());
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_ANDROID, Horde_String::lower($device->deviceType));
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_TOUCHDOWN, Horde_String::lower($device->clientType));
        $this->assertEquals(0, $device->multiplex);

        // Not-so-old-but-still-old Android.
        $fixture = [
            'userAgent' => 'MOTOROLA-Droid(4D6F7869SAM)/2.1707',
            'deviceType' => 'Android'];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $this->assertEquals(2, $device->getMajorVersion());
        $this->assertEquals(1707, $device->getMinorVersion());
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_ANDROID, Horde_String::lower($device->deviceType));
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_ANDROID, Horde_String::lower($device->clientType));
        $this->assertEquals(15, $device->multiplex);


        // KK Android (taken from SDK).
        $fixture = [
            'userAgent' => 'Android/4.4.2-EAS-1.3',
            'deviceType' => 'Android',
            'properties' => [Horde_ActiveSync_Device::OS => 'Android 4.4.2'],
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $this->assertEquals(4, $device->getMajorVersion());
        $this->assertEquals(4, $device->getMinorVersion());
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_ANDROID, Horde_String::lower($device->deviceType));
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_ANDROID, Horde_String::lower($device->clientType));
        $this->assertEquals(13, $device->multiplex);

        // Devices like this (from a Note 3) we simply can't sniff multiplex for
        // since there is no version string. Stuff like this would go in the
        // hook.
        $fixture = [
            'deviceType' => 'SAMSUNGSMN900V',
            'userAgent' => 'SAMSUNG-SM-N900V/101.403',
            'properties' => [Horde_ActiveSync_Device::OS => 'Android'],
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        // These are useless values, but still tests the reliability of the code
        $this->assertEquals(101, $device->getMajorVersion());
        $this->assertEquals(403, $device->getMinorVersion());
        $this->assertEquals('samsungsmn900v', Horde_String::lower($device->deviceType));
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_ANDROID, Horde_String::lower($device->clientType));
        $this->assertEquals(15, $device->multiplex);

        // Nine (From Note 3 running 4.4.2).
        $fixture = [
            'deviceType' => 'Android',
            'userAgent' => 'hltevzw/KOT49H',
            'properties' => [Horde_ActiveSync_Device::OS => 'Android 4.4.2.N900VVRUCNC4'],
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $device->id = '6E696E656331393035333833303331';

        $this->assertEquals(4, $device->getMajorVersion());
        $this->assertEquals('android', Horde_String::lower($device->deviceType));
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_NINE, Horde_String::lower($device->clientType));
        $this->assertEquals(0, $device->multiplex);

        // HTCOneMini2
        $fixture = [
            'userAgent' => 'HTC', // Don't think this matters here.
            'deviceType' => 'HTCOnemini2',
            'properties' => [Horde_ActiveSync_Device::OS => 'Android 4.4.2', Horde_ActiveSync_Device::MODEL => 'HTCOnemini2'],
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $this->assertEquals(4, $device->getMajorVersion());
        $this->assertEquals(4, $device->getMinorVersion());
        $this->assertEquals('htconemini2', Horde_String::lower($device->deviceType));
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_ANDROID, Horde_String::lower($device->clientType));
        $this->assertEquals(15, $device->multiplex);
    }

    public function testPoomContactsDate()
    {
        $tz = date_default_timezone_get();

        date_default_timezone_set('America/New_York');
        $state = $this->getMockBuilder('Horde_ActiveSync_State_Base')->disableOriginalConstructor()->getMock();

        // WindowsPhone.
        $fixture = ['deviceType' => 'windowsphone'];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $date = new Horde_Date('2003-09-24', 'UTC');
        $bday = $device->normalizePoomContactsDates($date);
        $this->assertEquals('2003-09-24', $bday->setTimezone('America/New_York')->format('Y-m-d'));

        // iOS (Sends as 00:00:00 localtime converted to UTC).
        $fixture = [
            'deviceType' => 'iPhone',
            'userAgent' => 'Apple-iPhone4C1/1002.329',
            'properties' => [Horde_ActiveSync_Device::OS => 'iOS 6.1.3 10B329']];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $date = new Horde_Date('1970-03-20');
        $bday = $device->normalizePoomContactsDates($date, true);
        $this->assertEquals('1970-03-20 00:00:00', (string) $bday);

        $date = new Horde_Date('1970-03-20T05:00:00.000Z');
        $bday = $device->normalizePoomContactsDates($date);
        $this->assertEquals('1970-03-20 00:00:00', (string) $bday->setTimezone('America/New_York'));

        // Try a positive UTC offset timezone
        date_default_timezone_set('Europe/Berlin');
        $fixture = [
            'deviceType' => 'iPhone',
            'userAgent' => 'Apple-iPhone4C1/1104.201',
            'properties' => [Horde_ActiveSync_Device::OS => 'iOS 7.1.1 11D201']];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $date = new Horde_Date('1966-07-22T23:00:00.000Z');
        $bday = $device->normalizePoomContactsDates($date);
        $bday->setTimezone(date_default_timezone_get());
        $this->assertEquals('1966-07-22', $bday->format('Y-m-d'));

        // Android
        date_default_timezone_set('Pacific/Honolulu');
        $fixture = ['deviceType' => 'android', 'userAgent' => 'Android/4.3.1-EAS-1.3'];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $date = new Horde_Date('2003-09-24 08:00:00', 'UTC');
        $bday = $device->normalizePoomContactsDates($date);
        $this->assertEquals('2003-09-24', $bday->setTimezone('Pacific/Honolulu')->format('Y-m-d'));

        // Note 3
        date_default_timezone_set('America/Chicago');
        $fixture = [
            'deviceType' => 'SAMSUNGSMN900V',
            'userAgent' => 'SAMSUNG-SM-N900V/101.403',
            'properties' => [Horde_ActiveSync_Device::OS => 'Android'],
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $date = new Horde_Date('1970-03-20');
        $bday = $device->normalizePoomContactsDates($date, true);
        $this->assertEquals('1970-03-20 00:00:00', (string) $bday);

        $fixture = [
            'deviceType' => 'Android',
            'userAgent' => 'hltevzw/KOT49H',
            'properties' => [Horde_ActiveSync_Device::OS => 'Android 4.4.2.N900VVRUCNC4'],
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $device->id = '6E696E656331393035333833303331';
        $date = new Horde_Date('1970-03-20');
        $bday = $device->normalizePoomContactsDates($date, true);
        $this->assertEquals('1970-03-20 00:00:00', (string) $bday);

        date_default_timezone_set($tz);
    }

    public function testOverrideClientType()
    {
        $fixture = [
            'deviceType' => 'SAMSUNGSMN900V',
            'userAgent' => 'SAMSUNG-SM-N900V/101.403',
            'properties' => [Horde_ActiveSync_Device::OS => 'Android'],
        ];
        $device = new Horde_ActiveSync_Device($this->getMockBuilder('Horde_ActiveSync_State_Base')->disableOriginalConstructor()->getMock(), $fixture);
        $this->assertEquals(Horde_ActiveSync_Device::TYPE_ANDROID, $device->clientType);
        $device->clientType = 'Samsung';
        $this->assertEquals('Samsung', $device->clientType);
    }

    public function testSupported()
    {
        $fixture = [
            'deviceType' => 'SAMSUNGSMN900V',
            'userAgent' => 'SAMSUNG-SM-N900V/101.403',
            'properties' => [Horde_ActiveSync_Device::OS => 'Android'],
        ];
        $device = new Horde_ActiveSync_Device($this->getMockBuilder('Horde_ActiveSync_State_Base')->disableOriginalConstructor()->getMock(), $fixture);
        $this->assertEmpty($device->supported);
        $device->supported = [];
        $device->supported['contacts'] = ['one', 'two'];
        $this->assertEquals($device->supported, ['contacts' => ['one', 'two']]);
    }

    public function testReassignsUidOnMoveQuirk()
    {
        $state = $this->getMockBuilder('Horde_ActiveSync_State_Base')->disableOriginalConstructor()->getMock();

        // Outlook 2013 has the quirk.
        $fixture = [
            'deviceType' => 'WindowsOutlook15',
            'userAgent' => 'Outlook/15.0 (15.0.4675.1000; MSI; x86)',
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $this->assertTrue($device->hasQuirk(Horde_ActiveSync_Device::QUIRK_REASSIGNS_UID_ON_MOVE));

        // Other clients do not.
        $fixture = [
            'deviceType' => 'iPhone',
            'userAgent' => 'Apple-iPhone6C1/1104.201',
            'properties' => [Horde_ActiveSync_Device::OS => 'iOS 9.0.2 13A452'],
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);
        $this->assertFalse($device->hasQuirk(Horde_ActiveSync_Device::QUIRK_REASSIGNS_UID_ON_MOVE));
    }

    public function testSearchNeedsCompleteDocumentFastQuirk()
    {
        $state = $this->getMockBuilder('Horde_ActiveSync_State_Base')->disableOriginalConstructor()->getMock();

        $gmail = new Horde_ActiveSync_Device($state, [
            'deviceType' => 'Android',
            'userAgent' => 'Android-Mail/2026.08.17.Release',
        ]);
        $this->assertTrue(
            $gmail->hasQuirk(Horde_ActiveSync_Device::QUIRK_SEARCH_NEEDS_COMPLETE_DOCUMENT_FAST)
        );

        $android = new Horde_ActiveSync_Device($state, [
            'deviceType' => 'Android',
            'userAgent' => 'Android/0.3',
        ]);
        $this->assertFalse(
            $android->hasQuirk(Horde_ActiveSync_Device::QUIRK_SEARCH_NEEDS_COMPLETE_DOCUMENT_FAST)
        );

        $ios = new Horde_ActiveSync_Device($state, [
            'deviceType' => 'iPhone',
            'userAgent' => 'Apple-iPhone6C1/1104.201',
            'properties' => [Horde_ActiveSync_Device::OS => 'iOS 9.0.2 13A452'],
        ]);
        $this->assertFalse(
            $ios->hasQuirk(Horde_ActiveSync_Device::QUIRK_SEARCH_NEEDS_COMPLETE_DOCUMENT_FAST)
        );

        $nine = new Horde_ActiveSync_Device($state, [
            'deviceType' => 'Android',
            'userAgent' => 'hltevzw/KOT49H',
            'properties' => [Horde_ActiveSync_Device::OS => 'Android 4.4.2.N900VVRUCNC4'],
        ]);
        $nine->id = '6E696E656331393035333833303331';
        $this->assertFalse(
            $nine->hasQuirk(Horde_ActiveSync_Device::QUIRK_SEARCH_NEEDS_COMPLETE_DOCUMENT_FAST)
        );
    }

    public function testIssetReportsNestedDeviceProperties()
    {
        $state = $this->getMockBuilder('Horde_ActiveSync_State_Base')->disableOriginalConstructor()->getMock();
        $fixture = [
            'properties' => [
                Horde_ActiveSync_Device::VERSION => '16.1',
            ],
        ];
        $device = new Horde_ActiveSync_Device($state, $fixture);

        $this->assertTrue(isset($device->version));
        $this->assertEquals('16.1', $device->version);
        $this->assertFalse(isset($device->announcedVersion));

        $emptyVersion = new Horde_ActiveSync_Device($state, [
            'properties' => [Horde_ActiveSync_Device::VERSION => ''],
        ]);
        $this->assertFalse(isset($emptyVersion->version));
    }

}
