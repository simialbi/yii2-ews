<?php
/**
 * @package yii2-ews
 * @author Simon Karlen <simi.albi@gmail.com>
 */

namespace simialbi\yii2\ews\conditions;

use jamesiarmes\PhpEws\Type\ConstantValueType;
use jamesiarmes\PhpEws\Type\FieldURIOrConstantType;
use jamesiarmes\PhpEws\Type\IsEqualToType;
use jamesiarmes\PhpEws\Type\IsGreaterThanOrEqualToType;
use jamesiarmes\PhpEws\Type\IsGreaterThanType;
use jamesiarmes\PhpEws\Type\IsLessThanOrEqualToType;
use jamesiarmes\PhpEws\Type\IsLessThanType;
use jamesiarmes\PhpEws\Type\IsNotEqualToType;
use Yii;
use yii\base\NotSupportedException;
use yii\db\ExpressionInterface;

class SimpleConditionBuilder extends \yii\db\conditions\SimpleConditionBuilder
{
    private const OPERATORS = [
        '=' => IsEqualToType::class,
        '!=' => IsNotEqualToType::class,
        '<>' => IsNotEqualToType::class,
        '>' => IsGreaterThanType::class,
        '>=' => IsGreaterThanOrEqualToType::class,
        '<' => IsLessThanType::class,
        '<=' => IsLessThanOrEqualToType::class
    ];

    /**
     * @var \simialbi\yii2\ews\QueryBuilder
     */
    protected $queryBuilder;

    /**
     * {@inheritDoc}
     * @return object
     * @throws \yii\base\InvalidConfigException|NotSupportedException
     */
    public function build(ExpressionInterface $expression, array &$params = []): object
    {
        /** @var \yii\db\conditions\SimpleCondition $expression */
        $operator = $expression->getOperator();
        if (!isset(self::OPERATORS[$operator])) {
            throw new NotSupportedException("The operator \"$operator\" is not supported by EWS.");
        }
        $value = $expression->getValue();
        if (!is_scalar($value)) {
            throw new NotSupportedException('Only scalar values can be compared.');
        }

        return Yii::createObject([
            'class' => self::OPERATORS[$operator],
            'FieldURI' => $this->queryBuilder->buildFieldUri($expression->getColumn()),
            'FieldURIOrConstant' => Yii::createObject([
                'class' => FieldURIOrConstantType::class,
                'Constant' => Yii::createObject([
                    'class' => ConstantValueType::class,
                    'Value' => is_bool($value) ? ($value ? 'true' : 'false') : $value
                ])
            ])
        ]);
    }
}
