# Exchange Web Services for yii2 (ActiveRecord-like models)
This extension provides an interface to work with Exchange Web Services. It's based on 
[php-ews](https://github.com/jamesiarmes/php-ews).

[![Latest Stable Version](https://poser.pugx.org/simialbi/yii2-ews/v/stable?format=flat-square)](https://packagist.org/packages/simialbi/yii2-rest-client)
[![Total Downloads](https://poser.pugx.org/simialbi/yii2-ews/downloads?format=flat-square)](https://packagist.org/packages/simialbi/yii2-rest-client)
[![License](https://poser.pugx.org/simialbi/yii2-ews/license?format=flat-square)](https://packagist.org/packages/simialbi/yii2-rest-client)
[![Build Status](https://github.com/simialbi/yii2-ews/actions/workflows/build.yml/badge.svg)](https://github.com/simialbi/yii2-ews/actions/workflows/build.yml)

## Resources
 * [php-ews](https://github.com/jamesiarmes/php-ews)
 * [EWS Reference](https://docs.microsoft.com/en-us/exchange/client-developer/web-service-reference/web-services-reference-for-exchange)

## Installation
The preferred way to install this extension is through [composer](http://getcomposer.org/download/).

Either run

```
$ php composer.phar require --prefer-dist simialbi/yii2-ews
```

or add

```
"simialbi/yii2-ews": "^1.0.0"
```

to the `require` section of your `composer.json`.

## Configuration
To use this extension, configure ews component in your application config:

```php
    'components' => [
        'ews' => [
            'class' => 'simialbi\yii2\ews\Connection',
            'server' => 'my-exchange.server.com',
            'username' => 'administrator',
            'password' => 'superSafePassword',
            // 'enableLogging' => true
            //TODO extend 
        ],
    ],
```

| Parameter          | Description                                                                                                      |
| ------------------ | ---------------------------------------------------------------------------------------------------------------- | 

## Usage
> TODO

## Teams meetings
Set `teamsMeetingUrl` on a `CalendarEvent` with an existing meeting url; join link, location and the property
Outlook needs for its "Join" button are added when saving. The meeting itself is not created by this extension.
Use the classic join link (`.../l/meetup-join/...`), short `.../meet/...` links don't contain the meeting ids.

```php
$event = new CalendarEvent([
    'subject' => 'Weekly',
    'start' => '2027-01-11 10:00 +01:00',
    'end' => '2027-01-11 11:00 +01:00',
    'teamsMeetingUrl' => $joinUrl,
    'requiredAttendees' => [new Attendee(['name' => 'Jane', 'email' => 'jane@example.com'])]
]);
$event->save(true, null, ['mailbox' => 'organizer@example.com']);
```

## Adding an EWS type
Extend `simialbi\yii2\ews\ActiveRecord`, implement `modelName()` and describe the attributes in the class doc
comment (`@property type $attribute => EwsField`). Field URIs used in queries are derived from the EWS field and
`uriPrefixes()`. Override the other static methods of `ActiveRecord` if the type needs special requests.

## Upgrading to 1.0
* Paging uses `IndexedPageView`, `offset()` is now the number of records to skip.
* Queries return all item and folder types the server sends, not only the first one.
* Unknown attributes, unsupported operators, `count()` and `exists()` throw an exception instead of being ignored.
* Updating folders throws a `NotSupportedException`.
* `QueryBuilder::merge()`, `Command::getResult()` and the `$method` argument of `Command::queryInternal()` are removed.

## License

**yii2-ews** is released under MIT license. See bundled [LICENSE](LICENSE) for details.
