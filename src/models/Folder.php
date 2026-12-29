<?php
/**
 * @package yii2-ews
 * @author Simon Karlen <simi.albi@gmail.com>
 */

namespace simialbi\yii2\ews\models;

use Yii;
use jamesiarmes\PhpEws\Type\TargetFolderIdType;
use jamesiarmes\PhpEws\Type\FolderResponseShapeType;
use jamesiarmes\PhpEws\Type\FolderIdType;
use jamesiarmes\PhpEws\Type\EmailAddressType;
use jamesiarmes\PhpEws\Type\DistinguishedFolderIdType;
use jamesiarmes\PhpEws\Request\GetFolderType;
use jamesiarmes\PhpEws\Request\FindFolderType;
use jamesiarmes\PhpEws\Request\DeleteFolderType;
use jamesiarmes\PhpEws\Request\CreateFolderType;
use jamesiarmes\PhpEws\Enumeration\DistinguishedFolderIdNameType;
use jamesiarmes\PhpEws\Enumeration\DisposalType;
use jamesiarmes\PhpEws\Enumeration\DefaultShapeNamesType;
use jamesiarmes\PhpEws\ArrayType\NonEmptyArrayOfBaseFolderIdsType;
use jamesiarmes\PhpEws\ArrayType\ArrayOfFoldersType;
use jamesiarmes\PhpEws\Type\FolderType;
use simialbi\yii2\ews\ActiveRecord;

/**
 * Class Folder
 * @package simialbi\yii2\ews\models
 *
 * @property string $id => \jamesiarmes\PhpEws\Type\FolderIdType:FolderId.Id
 * @property string $changeKey => \jamesiarmes\PhpEws\Type\FolderIdType:FolderId.ChangeKey
 * @property string $parentFolderId => \jamesiarmes\PhpEws\Type\FolderIdType:ParentFolderId.Id
 * @property string $parentFolderChangeKey => \jamesiarmes\PhpEws\Type\FolderIdType:ParentFolderId.ChangeKey
 * @property string $name => DisplayName
 * @property integer $unreadCount => UnreadCount
 * @property integer $totalCount => TotalCount
 * @property integer $childrenCount => ChildFolderCount
 */
class Folder extends ActiveRecord
{
    /**
     * {@inheritDoc}
     */
    public static function modelName(): string
    {
        return FolderType::class;
    }

    /**
     * {@inheritDoc}
     */
    public function rules(): array
    {
        return [
            [['id', 'changeKey', 'name'], 'string'],
            [['unreadCount', 'totalCount', 'childrenCount'], 'integer']
        ];
    }

    /**
     * {@inheritDoc}
     */
    public static function uriPrefixes(): array
    {
        return ['folder'];
    }

    /**
     * {@inheritDoc}
     */
    public static function findRequestClass(): string
    {
        return FindFolderType::class;
    }

    /**
     * {@inheritDoc}
     */
    public static function getRequestConfig(array $ids, array $changeKeys): array
    {
        return [
            'class' => GetFolderType::class,
            'FolderShape' => Yii::createObject([
                'class' => FolderResponseShapeType::class,
                'BaseShape' => DefaultShapeNamesType::ALL_PROPERTIES
            ]),
            'FolderIds' => static::folderIds($ids, $changeKeys)
        ];
    }

    /**
     * {@inheritDoc}
     *
     * The folder is created in `parentFolderId` if set, otherwise in the message folder root (or in the
     * distinguished folder of the model).
     */
    public static function createRequestConfig(array $items, array $params): array
    {
        $parent = $items[0]->ParentFolderId ?? null;
        if ($parent !== null) {
            $items[0]->ParentFolderId = null;
            $target = ['FolderId' => $parent];
        } else {
            $distinguished = [
                'class' => DistinguishedFolderIdType::class,
                'Id' => static::parentDistinguishedFolderId()
            ];
            if (!empty($params['mailbox'])) {
                $distinguished['Mailbox'] = Yii::createObject([
                    'class' => EmailAddressType::class,
                    'EmailAddress' => $params['mailbox']
                ]);
            }
            $target = ['DistinguishedFolderId' => Yii::createObject($distinguished)];
        }

        return [
            'class' => CreateFolderType::class,
            'ParentFolderId' => Yii::createObject(array_merge(['class' => TargetFolderIdType::class], $target)),
            'Folders' => Yii::createObject([
                'class' => ArrayOfFoldersType::class,
                static::ewsElementName() => $items
            ])
        ];
    }

    /**
     * {@inheritDoc}
     */
    public static function supportsUpdate(): bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     */
    public static function deleteRequestConfig(string $id, string $changeKey): array
    {
        return [
            'class' => DeleteFolderType::class,
            'DeleteType' => DisposalType::MOVE_TO_DELETED_ITEMS,
            'FolderIds' => static::folderIds([$id], [$changeKey])
        ];
    }

    /**
     * @return string where new folders are created by default
     */
    protected static function parentDistinguishedFolderId(): string
    {
        return DistinguishedFolderIdNameType::MESSAGE_ROOT;
    }

    /**
     * @param string[] $ids
     * @param string[] $changeKeys
     *
     * @return NonEmptyArrayOfBaseFolderIdsType
     * @throws \yii\base\InvalidConfigException
     */
    private static function folderIds(array $ids, array $changeKeys): NonEmptyArrayOfBaseFolderIdsType
    {
        $folderIds = [];
        foreach (array_values($ids) as $i => $id) {
            $folderIds[] = Yii::createObject([
                'class' => FolderIdType::class,
                'Id' => $id,
                'ChangeKey' => $changeKeys[$i] ?? null
            ]);
        }

        /** @noinspection PhpIncompatibleReturnTypeInspection */
        return Yii::createObject([
            'class' => NonEmptyArrayOfBaseFolderIdsType::class,
            'FolderId' => $folderIds
        ]);
    }
}
