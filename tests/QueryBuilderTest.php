<?php

namespace yiiunit\extensions\ews;

use jamesiarmes\PhpEws\Request\DeleteFolderType;
use jamesiarmes\PhpEws\Request\GetFolderType;
use simialbi\yii2\ews\models\Folder;
use simialbi\yii2\ews\models\Message;
use simialbi\yii2\ews\models\Task;
use simialbi\yii2\ews\models\TasksFolder;
use simialbi\yii2\ews\Query;
use yii\base\NotSupportedException;

class QueryBuilderTest extends TestCase
{
    public function testLimit()
    {
        $query = Folder::find()
            ->limit(10)
            ->offset(0);

        $this->assertEquals(10, $query->limit);
        $this->assertEquals(0, $query->offset);

        $command = $query->createCommand();
        $this->assertIsObject($command);

        /** @var \jamesiarmes\PhpEws\Request\FindFolderType $request */
        $request = $command->getRequest();
        $view = $request->IndexedPageFolderView;
        $this->assertEquals(10, $view->MaxEntriesReturned);
        $this->assertEquals(0, $view->Offset);
        $this->assertEquals('Beginning', $view->BasePoint);
    }

    public function testOffset()
    {
        $request = Message::find()->limit(10)->offset(10)->createCommand()->getRequest();

        $this->assertEquals(10, $request->IndexedPageItemView->MaxEntriesReturned);
        $this->assertEquals(10, $request->IndexedPageItemView->Offset);
    }

    public function testLikeAndNot()
    {
        $request = Message::find()
            ->where(['like', 'subject', 'foo'])
            ->andWhere(['not', ['isRead' => true]])
            ->createCommand()
            ->getRequest();

        $this->assertEquals('foo', $request->Restriction->And->Contains->Constant->Value);
        $this->assertEquals('true', $request->Restriction->And->Not->IsEqualTo->FieldURIOrConstant->Constant->Value);
    }

    public function testHashConditions()
    {
        $request = Message::find()->where(['subject' => ['a', 'b'], 'isRead' => false])->createCommand()->getRequest();

        $this->assertCount(2, $request->Restriction->And->Or->IsEqualTo);
        $this->assertEquals('message:IsRead', $request->Restriction->And->IsEqualTo->FieldURI->FieldURI);
    }

    public function testNotEqual()
    {
        $request = Message::find()->where(['!=', 'subject', 'a'])->createCommand()->getRequest();

        $this->assertEquals('item:Subject', $request->Restriction->IsNotEqualTo->FieldURI->FieldURI);
    }

    public function testTaskFieldUris()
    {
        $request = Task::find()->where(['subject' => 'a'])->orderBy('dueDate')->createCommand()->getRequest();

        $this->assertEquals('item:Subject', $request->Restriction->IsEqualTo->FieldURI->FieldURI);
        $this->assertEquals('task:DueDate', $request->SortOrder->FieldOrder[0]->FieldURI->FieldURI);
    }

    public function testQueryWithoutModel()
    {
        $request = (new Query())->where(['subject' => 'a'])->createCommand()->getRequest();

        $this->assertEquals('item:Subject', $request->Restriction->IsEqualTo->FieldURI->FieldURI);
    }

    public function testUnknownColumn()
    {
        $this->expectException(NotSupportedException::class);

        Message::find()->where(['foo' => 'a'])->createCommand();
    }

    public function testUnsupportedOperator()
    {
        $this->expectException(\yii\base\InvalidArgumentException::class);

        Message::find()->where(['in', 'subject', ['a']])->createCommand();
    }

    public function testFolderRequests()
    {
        $builder = Folder::getDb()->getQueryBuilder();
        $params = [];

        $get = Folder::find()->where(['id' => 'f'])->createCommand()->getRequest();
        $this->assertInstanceOf(GetFolderType::class, $get);

        $create = $builder->insert(TasksFolder::class, ['name' => 'n'], $params);
        $this->assertEquals('n', $create->Folders->TasksFolder[0]->DisplayName);
        $this->assertEquals('tasks', $create->ParentFolderId->DistinguishedFolderId->Id);

        $delete = $builder->delete(Folder::class, ['id' => 'f', 'changeKey' => 'c'], $params);
        $this->assertInstanceOf(DeleteFolderType::class, $delete);
        $this->assertEquals('f', $delete->FolderIds->FolderId[0]->Id);
    }

    public function testUpdateKeepsFalsyValues()
    {
        $params = [];
        $request = Message::getDb()->getQueryBuilder()->update(
            Message::class,
            ['isRead' => false, 'subject' => '', 'format' => 'Text'],
            ['id' => 'i', 'changeKey' => 'c'],
            $params
        );
        $updates = $request->ItemChanges->ItemChange[0]->Updates;

        // "format" without "body" must not be written
        $this->assertCount(1, $updates->SetItemField);
        $this->assertFalse($updates->SetItemField[0]->Message->IsRead);
        $this->assertEquals('item:Subject', $updates->DeleteItemField[0]->FieldURI->FieldURI);
    }
}
