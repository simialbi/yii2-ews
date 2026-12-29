<?php
/**
 * @package yii2-ews
 * @author Simon Karlen <simi.albi@gmail.com>
 */

namespace simialbi\yii2\ews;

use jamesiarmes\PhpEws\ArrayType\NonEmptyArrayOfBaseFolderIdsType;
use jamesiarmes\PhpEws\ArrayType\NonEmptyArrayOfBaseItemIdsType;
use jamesiarmes\PhpEws\ArrayType\NonEmptyArrayOfFieldOrdersType;
use jamesiarmes\PhpEws\ArrayType\NonEmptyArrayOfItemChangeDescriptionsType;
use jamesiarmes\PhpEws\ArrayType\NonEmptyArrayOfItemChangesType;
use jamesiarmes\PhpEws\Enumeration\ConflictResolutionType;
use jamesiarmes\PhpEws\Enumeration\DefaultShapeNamesType;
use jamesiarmes\PhpEws\Enumeration\IndexBasePointType;
use jamesiarmes\PhpEws\Enumeration\SortDirectionType;
use jamesiarmes\PhpEws\Request\BaseRequestType;
use jamesiarmes\PhpEws\Request\FindFolderType;
use jamesiarmes\PhpEws\Request\GetItemType;
use jamesiarmes\PhpEws\Request\UpdateItemType;
use jamesiarmes\PhpEws\Type\AggregateOnType;
use jamesiarmes\PhpEws\Type\ContainsExpressionType;
use jamesiarmes\PhpEws\Type\DeleteItemFieldType;
use jamesiarmes\PhpEws\Type\DistinguishedFolderIdType;
use jamesiarmes\PhpEws\Type\ExtendedPropertyType;
use jamesiarmes\PhpEws\Type\EmailAddressType;
use jamesiarmes\PhpEws\Type\FieldOrderType;
use jamesiarmes\PhpEws\Type\FolderIdType;
use jamesiarmes\PhpEws\Type\FolderResponseShapeType;
use jamesiarmes\PhpEws\Type\GroupByType;
use jamesiarmes\PhpEws\Type\IndexedPageViewType;
use jamesiarmes\PhpEws\Type\ItemChangeType;
use jamesiarmes\PhpEws\Type\ItemIdType;
use jamesiarmes\PhpEws\Type\PathToUnindexedFieldType;
use jamesiarmes\PhpEws\Type\RecurringMasterItemIdType;
use jamesiarmes\PhpEws\Type\RestrictionType;
use jamesiarmes\PhpEws\Type\SetItemFieldType;
use Recurr\Exception\InvalidRRule;
use Recurr\Rule;
use simialbi\yii2\ews\recurrence\transformers\ExchangeTransformer;
use Yii;
use yii\base\NotSupportedException;
use yii\db\ExpressionInterface;
use yii\helpers\ArrayHelper;
use yii\helpers\StringHelper;

/**
 * Class QueryBuilder
 *
 * Knowledge about the single EWS types lives in the model classes (see the static methods of [[ActiveRecord]]),
 * this class only composes the requests.
 *
 * @package simialbi\yii2\ews
 */
class QueryBuilder extends \yii\db\QueryBuilder
{
    /**
     * @var Connection the database connection.
     */
    public $db;

    /**
     * @var string|ActiveRecord class name of the model the current request is built for
     */
    private string|ActiveRecord $_modelClass = ActiveRecord::class;

    /**
     * Generates a ews Request instance from a Query object.
     *
     * @param Query $query the [[Query]] object from which the Request will be generated.
     * @param array $params the parameters to be injected to the generated request. These parameters will
     * be included in the result with the additional parameters generated during the query building process.
     *
     * @return array the generated Request (the first array element) and the corresponding parameters
     * injected to the request (the second array element).  The parameters returned
     * include those provided in `$params`.
     * @throws \yii\base\InvalidConfigException|NotSupportedException|\ReflectionException
     */
    public function build($query, $params = []): array
    {
        $this->_modelClass = $query instanceof ActiveQuery ? $query->modelClass : ActiveRecord::class;
        $modelClass = $this->_modelClass;
        $where = $query->where;

        if (isset($where['id'])) {
            $config = $modelClass::getRequestConfig((array)$where['id'], (array)($where['changeKey'] ?? []));
        } elseif (isset($where['masterId'])) {
            $config = $this->buildRecurringMaster($where['masterId']);
        } else {
            $requestClass = $modelClass::findRequestClass();
            if (empty($params['folderId'])) {
                $params['folderId'] = $modelClass::distinguishedFolderId();
            }
            $isFolderRequest = is_a($requestClass, FindFolderType::class, true);

            $config = array_merge(
                ['class' => $requestClass],
                $this->buildSelect($query->select, $params, $query->distinct, $query->selectOption),
                $this->buildFrom($query->from, $params),
                $this->buildWhere($where, $params),
                $this->buildOrderBy($query->orderBy),
                $this->buildLimit($query->limit, $query->offset),
                $this->buildGroupBy($query->groupBy)
            );
            if ($isFolderRequest) {
                unset($config['ItemShape']);
            } else {
                unset($config['FolderShape'], $config['IndexedPageFolderView']);
            }
        }

        return [Yii::createObject($config), $params];
    }

    /**
     * {@inheritDoc}
     *
     * @return array
     * @throws \yii\base\InvalidConfigException
     */
    public function buildSelect($columns, &$params, $distinct = false, $selectOption = null): array
    {
        $shapes = (new \ReflectionClass(DefaultShapeNamesType::class))->getConstants();
        if (!in_array($selectOption, $shapes, true)) {
            $selectOption = DefaultShapeNamesType::ALL_PROPERTIES;
        }

        $modelClass = $this->_modelClass;
        if (is_a($modelClass::findRequestClass(), FindFolderType::class, true)) {
            return [
                'FolderShape' => Yii::createObject([
                    'class' => FolderResponseShapeType::class,
                    'BaseShape' => $selectOption
                ])
            ];
        }

        return [
            'ItemShape' => Yii::createObject(array_merge($modelClass::itemShapeConfig($selectOption), [
                'ConvertHtmlCodePageToUTF8' => true
            ]))
        ];
    }

    /**
     * {@inheritDoc}
     *
     * @return array
     * @throws \yii\base\InvalidConfigException
     */
    public function buildFrom($tables, &$params): array
    {
        $tables = (array)$tables;
        $config = [
            'class' => NonEmptyArrayOfBaseFolderIdsType::class
        ];
        $mailboxes = (array)ArrayHelper::remove($tables, 'mailbox');

        if (!empty($tables)) {
            foreach ($tables as $from) {
                $config['FolderId'][] = Yii::createObject([
                    'class' => FolderIdType::class,
                    'Id' => $from
                ]);
            }
        } else {
            foreach ($mailboxes ?: [null] as $mailbox) {
                $folder = [
                    'class' => DistinguishedFolderIdType::class,
                    'Id' => $params['folderId']
                ];
                if ($mailbox !== null) {
                    $folder['Mailbox'] = Yii::createObject([
                        'class' => EmailAddressType::class,
                        'EmailAddress' => $mailbox
                    ]);
                }
                $config['DistinguishedFolderId'][] = Yii::createObject($folder);
            }
        }

        return ['ParentFolderIds' => Yii::createObject($config)];
    }

    /**
     * {@inheritDoc}
     * @return array
     * @throws \yii\base\InvalidConfigException|NotSupportedException
     */
    public function buildOrderBy($columns): array
    {
        if (empty($columns)) {
            return [];
        }
        $orders = [];
        foreach ($columns as $column => $direction) {
            $orders[] = Yii::createObject([
                'class' => FieldOrderType::class,
                'FieldURI' => $this->buildFieldUri($column),
                'Order' => ($direction === SORT_ASC) ? SortDirectionType::ASCENDING : SortDirectionType::DESCENDING
            ]);
        }

        return [
            'SortOrder' => Yii::createObject([
                'class' => NonEmptyArrayOfFieldOrdersType::class,
                'FieldOrder' => $orders
            ])
        ];
    }

    /**
     * {@inheritDoc}
     *
     * @param string $table active record class name
     *
     * @return BaseRequestType|object
     * @throws NotSupportedException|\yii\base\InvalidConfigException|\ReflectionException|InvalidRRule
     */
    public function insert($table, $columns, &$params): BaseRequestType
    {
        /** @var ActiveRecord $table */
        /** @noinspection PhpParamsInspection */
        $items = $this->prepareInsertValues($table, $columns, $params);
        $config = $table::createRequestConfig($items, $params);
        unset($params['mailbox'], $params['send']);

        /** @noinspection PhpIncompatibleReturnTypeInspection */
        return Yii::createObject($config);
    }

    /**
     * {@inheritDoc}
     *
     * @param string $table active record class name
     *
     * @return BaseRequestType|object|false
     * @throws NotSupportedException|\yii\base\InvalidConfigException|\ReflectionException
     */
    public function update($table, $columns, $condition, &$params): bool|BaseRequestType
    {
        /** @var ActiveRecord $table */
        if (!isset($condition['id']) || !isset($condition['changeKey'])) {
            // TODO warning
            return false;
        }
        if (!$table::supportsUpdate()) {
            throw new NotSupportedException('Update is not supported on ' . StringHelper::basename($table) . '.');
        }

        $config = array_merge([
            'class' => UpdateItemType::class,
            'ConflictResolution' => ConflictResolutionType::ALWAYS_OVERWRITE,
            'ItemChanges' => Yii::createObject([
                'class' => NonEmptyArrayOfItemChangesType::class,
                'ItemChange' => [
                    Yii::createObject([
                        'class' => ItemChangeType::class,
                        'ItemId' => Yii::createObject([
                            'class' => ItemIdType::class,
                            'Id' => $condition['id']
                        ]),
                        'Updates' => Yii::createObject(array_merge(
                            ['class' => NonEmptyArrayOfItemChangeDescriptionsType::class],
                            $this->prepareUpdateSets($table, $columns, $params)
                        ))
                    ])
                ]
            ])
        ], $table::updateRequestConfig());

        /** @noinspection PhpIncompatibleReturnTypeInspection */
        return Yii::createObject($config);
    }

    /**
     * {@inheritDoc}
     *
     * @param string|ActiveRecord $table active record class name
     *
     * @return BaseRequestType|object|false
     * @throws \yii\base\InvalidConfigException
     */
    public function delete($table, $condition, &$params): bool|BaseRequestType
    {
        if (!isset($condition['id']) || !isset($condition['changeKey'])) {
            // TODO warning
            return false;
        }

        /** @noinspection PhpIncompatibleReturnTypeInspection */
        return Yii::createObject($table::deleteRequestConfig($condition['id'], $condition['changeKey']));
    }

    /**
     * {@inheritDoc}
     * @return array
     * @throws \yii\base\InvalidConfigException|NotSupportedException
     */
    public function buildWhere($condition, &$params): array
    {
        $built = $this->buildCondition($condition, $params);
        if (!is_object($built)) {
            return [];
        }

        return [
            'Restriction' => Yii::createObject([
                'class' => RestrictionType::class,
                $this->getElementName($built) => $built
            ])
        ];
    }

    /**
     * {@inheritDoc}
     *
     * @return array
     * @throws \yii\base\InvalidConfigException|NotSupportedException
     */
    public function buildGroupBy($columns): array
    {
        if (empty($columns)) {
            return [];
        }
        $column = reset($columns);

        return [
            'GroupBy' => Yii::createObject([
                'class' => GroupByType::class,
                'FieldURI' => $this->buildFieldUri($column),
                'AggregateOn' => Yii::createObject([
                    'class' => AggregateOnType::class,
                    'FieldURI' => $this->buildFieldUri($column)
                ])
            ])
        ];
    }

    /**
     * {@inheritDoc}
     *
     * @return array
     * @throws \yii\base\InvalidConfigException
     */
    public function buildLimit($limit, $offset): array
    {
        $hasLimit = is_numeric($limit) && $limit >= 0;
        $hasOffset = is_numeric($offset) && $offset > 0;
        if (!$hasLimit && !$hasOffset) {
            return [];
        }

        $view = [
            'class' => IndexedPageViewType::class,
            'BasePoint' => IndexBasePointType::BEGINNING,
            'Offset' => $hasOffset ? (int)$offset : 0
        ];
        if ($hasLimit) {
            $view['MaxEntriesReturned'] = (int)$limit;
        }
        $modelClass = $this->_modelClass;
        $key = is_a($modelClass::findRequestClass(), FindFolderType::class, true)
            ? 'IndexedPageFolderView'
            : 'IndexedPageItemView';

        return [$key => Yii::createObject($view)];
    }

    /**
     * {@inheritDoc}
     * @return array|object
     * @throws \yii\base\InvalidConfigException|NotSupportedException
     */
    public function buildCondition($condition, &$params): object|array
    {
        if (empty($condition)) {
            return [];
        }

        if (is_array($condition)) {
            if (isset($condition['class'])) {
                return Yii::createObject($condition);
            }

            $condition = $this->createConditionFromArray($condition);
        }
        if (!$condition instanceof ExpressionInterface) {
            throw new NotSupportedException('String conditions are not supported by EWS.');
        }

        return $this->buildExpression($condition, $params);
    }

    /**
     * {@inheritDoc}
     * @return object|array
     */
    public function buildExpression(ExpressionInterface $expression, &$params = []): object|array
    {
        /** @var object|ExpressionInterface $expression */
        $expression = parent::buildExpression($expression, $params);

        return $expression;
    }

    /**
     * Get the field URI object of a column
     *
     * @param string $column attribute name of the current model
     *
     * @return PathToUnindexedFieldType
     * @throws NotSupportedException|\yii\base\InvalidConfigException
     */
    public function buildFieldUri(string $column): PathToUnindexedFieldType
    {
        $uri = $this->getUriFromProperty($column);
        if ($uri === null) {
            throw new NotSupportedException("The attribute \"$column\" can not be used in a query.");
        }

        /** @noinspection PhpIncompatibleReturnTypeInspection */
        return Yii::createObject([
            'class' => PathToUnindexedFieldType::class,
            'FieldURI' => $uri
        ]);
    }

    /**
     * Get field URI from property
     *
     * @param string $property
     *
     * @return string|null
     * @throws \ReflectionException
     */
    public function getUriFromProperty(string $property): ?string
    {
        $modelClass = $this->_modelClass;

        return $modelClass::fieldUri($property);
    }

    /**
     * Name of the property a search expression has to be assigned to
     *
     * @param object $expression
     *
     * @return string
     */
    public function getElementName(object $expression): string
    {
        if ($expression instanceof ContainsExpressionType) {
            return 'Contains';
        }

        // Strip "Type"
        return substr(StringHelper::basename(get_class($expression)), 0, -4);
    }

    /**
     * {@inheritDoc}
     * @return object[] the EWS objects to create
     * @throws NotSupportedException|\yii\base\InvalidConfigException|\ReflectionException|InvalidRRule
     */
    protected function prepareInsertValues($table, $columns, $params = []): array
    {
        /** @var ActiveRecord $table */
        if ($columns instanceof Query) {
            throw new NotSupportedException('Nesting is not supported by EWS');
        }
        $mapping = $table::attributeMapping();

        $extended = $table::extendedProperties();

        $config = [];
        foreach ($columns as $name => $value) {
            if (isset($extended[$name])) {
                if ($value !== null && $value !== '') {
                    $config['ExtendedProperty'][] = $this->createExtendedProperty($table, $extended[$name], $value);
                }
                continue;
            }
            if ($value === null || !isset($mapping[$name]['foreignField']) || $mapping[$name]['readOnly']) {
                continue;
            }

            $value = $this->castDataType($mapping[$name]['dataType'], $value, true, $params);
            $config = ArrayHelper::merge($config, $this->buildFieldConfig($mapping[$name], $value));
        }

        return [$this->createElement($table, $config)];
    }

    /**
     * {@inheritDoc}
     * @return array the `SetItemField` and `DeleteItemField` entries of the update
     * @throws \yii\base\InvalidConfigException|\ReflectionException
     */
    protected function prepareUpdateSets($table, $columns, $params = []): array
    {
        $this->_modelClass = $table;
        /** @var ActiveRecord $table */
        $mapping = $table::attributeMapping();
        $extended = $table::extendedProperties();
        $sets = [];
        $deletes = [];
        $result = [];
        foreach ($columns as $name => $value) {
            if (isset($extended[$name])) {
                $uri = $table::extendedFieldUri($extended[$name]);
                if ($value === null || $value === '') {
                    $result['DeleteItemField'][] = Yii::createObject([
                        'class' => DeleteItemFieldType::class,
                        'ExtendedFieldURI' => $uri
                    ]);
                } else {
                    $property = $this->createExtendedProperty($table, $extended[$name], $value);
                    $result['SetItemField'][] = Yii::createObject([
                        'class' => SetItemFieldType::class,
                        'ExtendedFieldURI' => $uri,
                        $table::ewsElementName() => $this->createElement($table, ['ExtendedProperty' => [$property]])
                    ]);
                }
                continue;
            }
            if (!isset($mapping[$name]['foreignField']) || $mapping[$name]['readOnly']) {
                continue;
            }
            // Ids are assigned by the server and can't be changed
            if (preg_match('#^(ItemId|FolderId|ParentFolderId)\.#', $mapping[$name]['foreignField'])) {
                continue;
            }
            if (null === ($uri = $this->getUriFromProperty($name))) {
                continue;
            }

            $isPart = str_contains($mapping[$name]['foreignField'], '.');
            if (!$isPart && ($value === null || $value === '' || $value === [])) {
                $deletes[$uri] = true;
                continue;
            }

            try {
                $value = $this->castDataType($mapping[$name]['dataType'], $value, false, $params);
            } catch (NotSupportedException|InvalidRRule) {
                continue;
            }

            $sets[$uri] = ArrayHelper::merge($sets[$uri] ?? [], $this->buildFieldConfig($mapping[$name], $value));
        }

        foreach ($sets as $uri => $config) {
            // Writing the body type without the body would erase the body
            if (isset($config['Body']) && !array_key_exists('_', $config['Body'])) {
                continue;
            }
            $result['SetItemField'][] = Yii::createObject([
                'class' => SetItemFieldType::class,
                'FieldURI' => Yii::createObject(['class' => PathToUnindexedFieldType::class, 'FieldURI' => $uri]),
                $table::ewsElementName() => $this->createElement($table, $config)
            ]);
        }
        foreach (array_keys($deletes) as $uri) {
            $result['DeleteItemField'][] = Yii::createObject([
                'class' => DeleteItemFieldType::class,
                'FieldURI' => Yii::createObject(['class' => PathToUnindexedFieldType::class, 'FieldURI' => $uri])
            ]);
        }

        return $result;
    }

    /**
     * @param array $dataType
     * @param mixed $value
     * @param boolean $isInsert
     * @param array $params
     *
     * @return mixed
     * @throws NotSupportedException|\yii\base\InvalidConfigException|\ReflectionException|InvalidRRule
     */
    protected function castDataType(array $dataType, mixed $value, bool $isInsert = true, array $params = []): mixed
    {
        if (count($dataType) > 1) {
            if (false !== in_array('\\DateTime', $dataType)) {
                $dataType = 'DateTime';
            } elseif (false !== in_array('\\Recurr\\Rule', $dataType)) {
                $dataType = 'Recurrence';
            } else {
                $dataType = 'string';
            }
        } else {
            $dataType = $dataType[0];
        }

        if (StringHelper::endsWith($dataType, '[]')) {
            $dataType = substr($dataType, 0, -2);
            if (!is_array($value)) {
                $value = [$value];
            }
        }

        // Typecast
        switch ($dataType) {
            case 'int':
            case 'integer':
                $value = (int)$value;
                break;
            case 'boolean':
            case 'bool':
                $value = (bool)$value;
                break;
            case 'double':
            case 'float':
                $value = (float)$value;
                break;
            case 'string':
                if (is_float($value)) {
                    $value = StringHelper::floatToString($value);
                }
                $value = (string)$value;
                break;
            case 'DateTime':
                $value = Yii::$app->formatter->asDatetime($value, 'yyyy-MM-dd\'T\'HH:mm:ssxxx');
                break;
            case 'Recurrence':
                if (empty($value)) {
                    break;
                }
                $t = new ExchangeTransformer();
                if (is_string($value)) {
                    $value = Rule::createFromString($value);
                }
                $value = $t->transformRecurrenceToEws($value);
                break;
            default:
                if (!$isInsert) {
                    throw new NotSupportedException();
                }
                if (class_exists("simialbi\\yii2\\ews\\models\\$dataType")) {
                    if (is_array($value)) {
                        foreach ($value as $k => $item) {
                            /** @var ActiveRecord $item */
                            $value[$k] = $this->prepareInsertValues(get_class($item), $item->getDirtyAttributes(), $params)[0];
                        }
                    } else {
                        /** @var ActiveRecord $value */
                        $value = $this->prepareInsertValues(get_class($value), $value->getDirtyAttributes(), $params);
                    }
                }
                break;
        }

        return $value;
    }

    /**
     * {@inheritDoc}
     *
     * Only conditions which can be expressed in EWS are listed, all others lead to an exception.
     */
    protected function defaultExpressionBuilders(): array
    {
        return [
            'yii\db\conditions\ConjunctionCondition' => 'simialbi\yii2\ews\conditions\ConjunctionConditionBuilder',
            'yii\db\conditions\NotCondition' => 'simialbi\yii2\ews\conditions\NotConditionBuilder',
            'yii\db\conditions\AndCondition' => 'simialbi\yii2\ews\conditions\ConjunctionConditionBuilder',
            'yii\db\conditions\OrCondition' => 'simialbi\yii2\ews\conditions\ConjunctionConditionBuilder',
            'yii\db\conditions\LikeCondition' => 'simialbi\yii2\ews\conditions\LikeConditionBuilder',
            'yii\db\conditions\SimpleCondition' => 'simialbi\yii2\ews\conditions\SimpleConditionBuilder',
            'yii\db\conditions\HashCondition' => 'simialbi\yii2\ews\conditions\HashConditionBuilder',
        ];
    }

    /**
     * @param mixed $masterId id of an occurrence
     *
     * @return array request configuration to get the recurring master of an occurrence
     * @throws \yii\base\InvalidConfigException
     */
    private function buildRecurringMaster(mixed $masterId): array
    {
        $modelClass = $this->_modelClass;

        return [
            'class' => GetItemType::class,
            'ItemShape' => Yii::createObject($modelClass::itemShapeConfig()),
            'ItemIds' => Yii::createObject([
                'class' => NonEmptyArrayOfBaseItemIdsType::class,
                'RecurringMasterItemId' => Yii::createObject([
                    'class' => RecurringMasterItemIdType::class,
                    'OccurrenceId' => $masterId
                ])
            ])
        ];
    }

    /**
     * @param string|ActiveRecord $table active record class name
     * @param string $propertyName
     * @param mixed $value
     *
     * @return ExtendedPropertyType
     * @throws \yii\base\InvalidConfigException
     */
    private function createExtendedProperty(string|ActiveRecord $table, string $propertyName, mixed $value): ExtendedPropertyType
    {
        /** @noinspection PhpIncompatibleReturnTypeInspection */
        return Yii::createObject([
            'class' => ExtendedPropertyType::class,
            'ExtendedFieldURI' => $table::extendedFieldUri($propertyName),
            'Value' => (string)$value
        ]);
    }

    /**
     * Configuration of a single attribute, nested if the EWS field is a property of another type
     *
     * @param array $mapping attribute mapping entry
     * @param mixed $value casted value
     *
     * @return array
     */
    private function buildFieldConfig(array $mapping, mixed $value): array
    {
        [$field, $property] = array_pad(explode('.', $mapping['foreignField'], 2), 2, null);

        if ($property === null) {
            return [$field => $value];
        }

        return [$field => ['class' => $mapping['foreignModel'], $property => $value]];
    }

    /**
     * @param string|ActiveRecord $table active record class name
     * @param array $config field configurations as returned by [[buildFieldConfig()]]
     *
     * @return object
     * @throws \yii\base\InvalidConfigException
     */
    private function createElement(string|ActiveRecord $table, array $config): object
    {
        foreach ($config as $field => $value) {
            if (is_array($value) && isset($value['class'])) {
                $config[$field] = Yii::createObject($value);
            }
        }
        $config['class'] = $table::modelName();

        /** @noinspection PhpIncompatibleReturnTypeInspection */
        return Yii::createObject($config);
    }
}
