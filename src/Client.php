<?php
/**
 * @package yii2-ews
 * @author Simon Karlen <simi.albi@outlook.com>
 */

namespace simialbi\yii2\ews;

use jamesiarmes\PhpEws\ClassMap;
use jamesiarmes\PhpNtlm\SoapClient;
use Yii;
use yii\base\InvalidConfigException;

class Client extends \jamesiarmes\PhpEws\Client
{
    /**
     * @var string explicit location (prevent auto generate)
     */
    protected string $location;

    /**
     * {@inheritDoc}
     * @param string $timezone The default timezone to set (Exchange format). Defaults to `W. Europe standard time`.
     * @throws InvalidConfigException
     */
    public function __construct($server = null, $username = null, $password = null, $version = self::VERSION_2013, ?string $timezone = null)
    {
        parent::__construct($server, $username, $password, $version);

        if ($timezone) {
            $this->setTimezone($timezone);
        }
    }

    /**
     * Sets the location property
     *
     * @param string $location
     */
    public function setLocation(string $location): void
    {
        $this->location = $location;

        // We need to reinitialize the SOAP client.
        $this->soap = null;
    }

    /**
     * {@inheritDoc}
     * @throws \SoapFault
     */
    protected function initializeSoapClient(): SoapClient
    {
        $this->soap = new SoapClient(
            Yii::getAlias('@vendor/php-ews/php-ews/src/assets/services.wsdl'),
            [
                'user' => $this->username,
                'password' => $this->password,
                'location' => $this->location ?? 'https://' . $this->server . '/EWS/Exchange.asmx',
                'classmap' => ClassMap::getMap(),
                'curlopts' => $this->curl_options,
                'features' => SOAP_SINGLE_ELEMENT_ARRAYS,
                'trace'    => defined('YII_DEBUG') ? (int)YII_DEBUG : 0
            ]
        );

        return $this->soap;
    }
}
