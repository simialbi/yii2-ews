<?php
/**
 * @package yii2-ews
 * @author Simon Karlen <simi.albi@gmail.com>
 */

namespace yiiunit\extensions\ews;

use jamesiarmes\PhpEws\Type\FolderIdType;
use simialbi\yii2\ews\Client;
use simialbi\yii2\ews\Connection;
use simialbi\yii2\ews\Exception;
use simialbi\yii2\ews\models\Folder;
use simialbi\yii2\ews\models\Message;
use Yii;

class CommandTest extends TestCase
{
    public function testQueryReturnsAllItemTypes()
    {
        $this->mockResponse('FindItem', [
            $this->message(['RootFolder' => (object)['Items' => (object)[
                'Message' => [(object)['Subject' => 'a']],
                'MeetingRequest' => [(object)['Subject' => 'b']]
            ]]])
        ]);

        $models = Message::find()->all();

        $this->assertEquals(['a', 'b'], array_column($models, 'subject'));
    }

    public function testQueryIgnoresMissingItems()
    {
        $this->mockResponse('GetItem', [
            $this->message([], 'ErrorItemNotFound'),
            $this->message(['Items' => (object)['Message' => [(object)['Subject' => 'a']]]])
        ]);

        $this->assertCount(1, Message::find()->where(['id' => ['x', 'y']])->all());
    }

    public function testQueryError()
    {
        $this->mockResponse('FindFolder', [$this->message([], 'ErrorAccessDenied')]);
        $this->expectException(Exception::class);

        Folder::find()->all();
    }

    public function testInsertSetsPrimaryKey()
    {
        $folderId = new FolderIdType();
        $folderId->Id = 'i';
        $folderId->ChangeKey = 'c';
        $this->mockResponse('CreateFolder', [
            $this->message(['Folders' => (object)['Folder' => [(object)[
                'FolderId' => $folderId
            ]]]])
        ]);
        $folder = new Folder(['name' => 'n']);

        $this->assertTrue($folder->save());
        $this->assertEquals(['id' => 'i', 'changeKey' => 'c'], $folder->getOldPrimaryKey(true));
    }

    public function testInsertWithoutReturnedId()
    {
        // Sent messages have no id
        $this->mockResponse('CreateItem', [$this->message(['Items' => (object)['Message' => []]])]);
        $message = new Message(['subject' => 'a']);

        $this->assertTrue($message->save());
        $this->assertNull($message->id);
    }

    private function message(array $properties, string $code = 'NoError'): object
    {
        return (object)array_merge([
            'ResponseCode' => $code,
            'ResponseClass' => $code === 'NoError' ? 'Success' : 'Error',
            'MessageText' => $code
        ], $properties);
    }

    private function mockResponse(string $method, array $messages): void
    {
        $client = new class extends Client {
            public object $response;

            public function __construct()
            {
                parent::__construct('localhost', 'user', 'password');
            }

            public function FindItem($request)
            {
                return $this->response;
            }

            public function FindFolder($request)
            {
                return $this->response;
            }

            public function GetItem($request)
            {
                return $this->response;
            }

            public function CreateItem($request)
            {
                return $this->response;
            }

            public function CreateFolder($request)
            {
                return $this->response;
            }
        };
        $client->response = (object)[
            'ResponseMessages' => (object)["{$method}ResponseMessage" => $messages]
        ];

        $connection = new class extends Connection {
            public Client $mock;

            public function getClient(): Client
            {
                return $this->mock;
            }
        };
        $connection->mock = $client;
        Yii::$app->set('ews', $connection);
    }
}
