<?php
/**
 * @package yii2-ews
 * @author Simon Karlen <simi.albi@gmail.com>
 */

namespace simialbi\yii2\ews;

use jamesiarmes\PhpEws\ArrayType\NonEmptyArrayOfAllItemsType;
use jamesiarmes\PhpEws\ArrayType\NonEmptyArrayOfBaseItemIdsType;
use jamesiarmes\PhpEws\ArrayType\NonEmptyArrayOfPathsToElementType;
use jamesiarmes\PhpEws\Enumeration\DefaultShapeNamesType;
use jamesiarmes\PhpEws\Enumeration\DisposalType;
use jamesiarmes\PhpEws\Enumeration\DistinguishedFolderIdNameType;
use jamesiarmes\PhpEws\Enumeration\DistinguishedPropertySetType;
use jamesiarmes\PhpEws\Enumeration\MapiPropertyTypeType;
use jamesiarmes\PhpEws\Enumeration\UnindexedFieldURIType;
use jamesiarmes\PhpEws\Request\CreateItemType;
use jamesiarmes\PhpEws\Request\DeleteItemType;
use jamesiarmes\PhpEws\Request\FindItemType;
use jamesiarmes\PhpEws\Request\GetItemType;
use jamesiarmes\PhpEws\Type\ItemIdType;
use jamesiarmes\PhpEws\Type\ItemResponseShapeType;
use jamesiarmes\PhpEws\Type\PathToExtendedFieldType;
use Yii;
use yii\base\InvalidConfigException;
use yii\db\BaseActiveRecord;
use yii\helpers\ArrayHelper;
use yii\helpers\StringHelper;

/**
 * Class ActiveRecord
 *
 * @property string $id => \jamesiarmes\PhpEws\Type\ItemIdType:ItemId.Id
 * @property string $changeKey => \jamesiarmes\PhpEws\Type\ItemIdType:ItemId.ChangeKey
 * @property string $parentFolderId => \jamesiarmes\PhpEws\Type\FolderIdType:ParentFolderId.Id
 * @property string $parentFolderChangeKey => \jamesiarmes\PhpEws\Type\FolderIdType:ParentFolderId.ChangeKey
 */
class ActiveRecord extends BaseActiveRecord
{
    /**
     * @var array
     */
    private array $_attributeFields = [];

    /**
     * Declares the name of the corresponding php ews model name.
     * @return string
     * @throws InvalidConfigException
     */
    public static function modelName(): string
    {
        throw new InvalidConfigException(__METHOD__ . ' must be overridden.');
    }

    /**
     * Name of the property which holds this type in EWS collections (e.g. `CalendarItem` or `Folder`).
     *
     * @return string
     * @throws InvalidConfigException
     */
    public static function ewsElementName(): string
    {
        // Strip "Type"
        return substr(StringHelper::basename(static::modelName()), 0, -4);
    }

    /**
     * Namespaces of the EWS field URIs of this model, ordered by precedence.
     *
     * @return string[]
     */
    public static function uriPrefixes(): array
    {
        return ['item'];
    }

    /**
     * Get the EWS field URI of an attribute. It's derived from the mapped EWS field, e.g. `Subject` becomes
     * `item:Subject` and `Body._` becomes `item:Body`.
     *
     * @param string $attribute attribute name
     *
     * @return string|null null if there is no URI for this attribute
     * @throws \ReflectionException
     */
    public static function fieldUri(string $attribute): ?string
    {
        static $validUris;
        $validUris ??= array_flip((new \ReflectionClass(UnindexedFieldURIType::class))->getConstants());

        $field = static::attributeMapping()[$attribute]['foreignField'] ?? null;
        if ($field === null) {
            // Queries without a model class have no mapping, fall back to the attribute name
            if (static::class !== self::class) {
                return null;
            }
            $field = ucfirst($attribute);
        }
        if (StringHelper::endsWith($field, '.ChangeKey')) {
            return null;
        }
        $field = explode('.', $field)[0];

        foreach (static::uriPrefixes() as $prefix) {
            if (isset($validUris["$prefix:$field"])) {
                return "$prefix:$field";
            }
        }

        return null;
    }

    /**
     * Attributes which are stored as custom (extended) string properties in the "PublicStrings" property set.
     *
     * @return string[] attribute name => property name
     */
    public static function extendedProperties(): array
    {
        return [];
    }

    /**
     * @param string $propertyName name of an extended property
     *
     * @return PathToExtendedFieldType
     * @throws InvalidConfigException
     */
    public static function extendedFieldUri(string $propertyName): PathToExtendedFieldType
    {
        /** @noinspection PhpIncompatibleReturnTypeInspection */
        return Yii::createObject([
            'class' => PathToExtendedFieldType::class,
            'DistinguishedPropertySetId' => DistinguishedPropertySetType::PUBLIC_STRINGS,
            'PropertyName' => $propertyName,
            'PropertyType' => MapiPropertyTypeType::STRING
        ]);
    }

    /**
     * Configuration of the response shape of an item request
     *
     * @param string $baseShape one of the [[DefaultShapeNamesType]] constants
     *
     * @return array
     * @throws InvalidConfigException
     */
    public static function itemShapeConfig(string $baseShape = DefaultShapeNamesType::ALL_PROPERTIES): array
    {
        $config = [
            'class' => ItemResponseShapeType::class,
            'BaseShape' => $baseShape
        ];
        // Extended properties are only returned if explicitly requested
        if ($properties = static::extendedProperties()) {
            $config['AdditionalProperties'] = Yii::createObject([
                'class' => NonEmptyArrayOfPathsToElementType::class,
                'ExtendedFieldURI' => array_map([static::class, 'extendedFieldUri'], array_values($properties))
            ]);
        }

        return $config;
    }

    /**
     * The folder to search in and to save to if nothing else is specified.
     *
     * @return string one of the [[DistinguishedFolderIdNameType]] constants
     */
    public static function distinguishedFolderId(): string
    {
        return DistinguishedFolderIdNameType::INBOX;
    }

    /**
     * @return string class name of the request used to search records
     */
    public static function findRequestClass(): string
    {
        return FindItemType::class;
    }

    /**
     * Request configuration to fetch records by their id.
     *
     * @param string[] $ids
     * @param string[] $changeKeys
     *
     * @return array
     * @throws InvalidConfigException
     */
    public static function getRequestConfig(array $ids, array $changeKeys): array
    {
        $itemIds = [];
        foreach (array_values($ids) as $i => $id) {
            $itemIds[] = Yii::createObject([
                'class' => ItemIdType::class,
                'Id' => $id,
                'ChangeKey' => $changeKeys[$i] ?? null
            ]);
        }

        return [
            'class' => GetItemType::class,
            'ItemShape' => Yii::createObject(static::itemShapeConfig()),
            'ItemIds' => Yii::createObject([
                'class' => NonEmptyArrayOfBaseItemIdsType::class,
                'ItemId' => $itemIds
            ])
        ];
    }

    /**
     * Request configuration to create records.
     *
     * @param object[] $items the EWS objects to create
     * @param array $params additional parameters like `mailbox` or `send`
     *
     * @return array
     * @throws InvalidConfigException
     */
    public static function createRequestConfig(array $items, array $params): array
    {
        return [
            'class' => CreateItemType::class,
            'Items' => Yii::createObject([
                'class' => NonEmptyArrayOfAllItemsType::class,
                static::ewsElementName() => $items
            ])
        ];
    }

    /**
     * @return bool whether records of this type can be updated
     */
    public static function supportsUpdate(): bool
    {
        return true;
    }

    /**
     * @return array type specific configuration of the update request
     */
    public static function updateRequestConfig(): array
    {
        return [];
    }

    /**
     * Request configuration to delete a record.
     *
     * @param string $id
     * @param string $changeKey
     *
     * @return array
     * @throws InvalidConfigException
     */
    public static function deleteRequestConfig(string $id, string $changeKey): array
    {
        return [
            'class' => DeleteItemType::class,
            'DeleteType' => DisposalType::MOVE_TO_DELETED_ITEMS,
            'ItemIds' => Yii::createObject([
                'class' => NonEmptyArrayOfBaseItemIdsType::class,
                'ItemId' => [
                    Yii::createObject([
                        'class' => ItemIdType::class,
                        'Id' => $id,
                        'ChangeKey' => $changeKey
                    ])
                ]
            ])
        ];
    }

    /**
     * Declares the representative fields from this AR class with the corresponding ews class.
     *
     * @return array
     * @throws \ReflectionException|\Exception
     */
    public static function attributeMapping(): array
    {
        return self::parseAttributes()[1];
    }

    /**
     * {@inheritDoc}
     */
    public static function primaryKey(): array
    {
        return ['id', 'changeKey'];
    }

    /**
     * {@inheritDoc}
     * @throws InvalidConfigException
     */
    public static function find(): ActiveQuery
    {
        return Yii::createObject(ActiveQuery::class, [get_called_class()]);
    }

    /**
     * {@inheritDoc}
     * @return \simialbi\yii2\ews\Connection
     * @throws InvalidConfigException
     */
    public static function getDb(): Connection
    {
        return Yii::$app->get('ews');
    }

    /**
     * {@inheritDoc}
     * @return boolean
     * @throws \yii\base\NotSupportedException|Exception|InvalidConfigException|\ReflectionException
     */
    public static function updateAll($attributes, $condition = null): bool
    {
        $command = static::getDb()->createCommand();
        $command->update(static::class, $attributes, $condition);

        return $command->execute() !== false;
    }

    /**
     * {@inheritDoc}
     *
     * @return boolean
     * @throws Exception|InvalidConfigException
     */
    public static function deleteAll($condition = null): bool
    {
        $command = static::getDb()->createCommand();
        $command->delete(static::class, $condition);

        return $command->execute() !== false;
    }

    /**
     * Parse attributes from PHP doc and return
     * @return array
     * @throws \ReflectionException|\Exception
     */
    private static function parseAttributes(): array
    {
        // Parsing is needed for every row of a result, so only do it once per class
        static $cache = [];
        if (isset($cache[static::class])) {
            return $cache[static::class];
        }
        $regex = '#^@property(?:-(read|write))?(?:\s+([^\s]+))?\s+\$([a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)(?:\s+=>\s+(\\\\[\\\\a-zA-Z0-9\x7f-\xff]+)?:?([a-zA-Z0-9\x7f-\xff._]+))?#';
//        $typeRegex = '#^(bool(ean)?|int(eger)?|float|double|string|array)$#';
        $reflection = new \ReflectionClass(static::class);
        $docLines = preg_split('~\R~u', $reflection->getDocComment());
        $attributeFields = [];
        $attributeMeta = [];
        foreach ($docLines as $docLine) {
            $matches = [];
            $docLine = ltrim($docLine, "\t* ");
            if (preg_match($regex, $docLine, $matches) && isset($matches[3])) {
                if (empty($matches[2])) {
                    continue;
                }
                $attributeFields[] = $matches[3];
                $attributeMeta[$matches[3]] = [
                    'readOnly' => $matches[1] === 'read',
                    'dataType' => explode('|', $matches[2]),
                    'foreignModel' => empty(ArrayHelper::getValue($matches, 4)) ? null : ArrayHelper::getValue($matches, 4),
                    'foreignField' => ArrayHelper::getValue($matches, 5)
                ];
            }
        }

        return $cache[static::class] = [$attributeFields, $attributeMeta];
    }

    /**
     * {@inheritDoc}
     * @throws \ReflectionException
     */
    public function attributes(): array
    {
        if (empty($this->_attributeFields)) {
            [$this->_attributeFields,] = self::parseAttributes();
        }

        return $this->_attributeFields;
    }

    /**
     * {@inheritDoc}
     * @param array $params the binding parameters that will be generated by this method.
     * They should be bound to the DB command later.
     *
     * @throws \Throwable
     * @throws \yii\db\Exception
     * @throws \yii\db\StaleObjectException
     */
    public function save($runValidation = true, $attributeNames = null, array $params = []): bool
    {
        if ($this->getIsNewRecord()) {
            return $this->insert($runValidation, $attributeNames, $params);
        }

        return $this->update($runValidation, $attributeNames) !== false;
    }

    /**
     * {@inheritDoc}
     * @param array $params the binding parameters that will be generated by this method.
     * They should be bound to the DB command later.
     *
     * @throws \Exception|\Throwable in case insert failed.
     */
    public function insert($runValidation = true, $attributes = null, array $params = []): bool
    {
        if ($runValidation && !$this->validate($attributes)) {
            Yii::info('Model not inserted due to validation error.', __METHOD__);

            return false;
        }

        if (!$this->beforeSave(true)) {
            return false;
        }
        $values = $this->getDirtyAttributes($attributes);
        $result = static::getDb()->createCommand()->insert(static::class, $values, $params)->execute();
        if ($result === false) {
            return false;
        }

        // Some operations (e.g. sending a message) don't return an id
        if (is_object($result)) {
            $this->setAttribute('id', $result->Id);
            $this->setAttribute('changeKey', $result->ChangeKey);
        }

        $changedAttributes = array_fill_keys(array_keys($values), null);
        // Keep the primary key in the old attributes, it's needed to update or delete the record
        $this->setOldAttributes($this->getAttributes());
        $this->afterSave(true, $changedAttributes);

        return true;
    }

    /**
     * Typecast a date from exchange format
     *
     * @param string|null $value The date time string
     *
     * @return string|null The formatted date time string
     * @throws InvalidConfigException
     */
    public function typeCastDateTime(?string $value): ?string
    {
        return ($value === null) ? null : Yii::$app->formatter->asDatetime($value, 'yyyy-MM-dd HH:mm xxx');
    }
}
