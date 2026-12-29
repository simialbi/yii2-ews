<?php
/**
 * @package yii2-ews
 * @author Simon Karlen <simi.albi@gmail.com>
 */

namespace simialbi\yii2\ews\conditions;

use jamesiarmes\PhpEws\Enumeration\ContainmentComparisonType;
use jamesiarmes\PhpEws\Enumeration\ContainmentModeType;
use jamesiarmes\PhpEws\Type\ConstantValueType;
use jamesiarmes\PhpEws\Type\ContainsExpressionType;
use jamesiarmes\PhpEws\Type\NotType;
use Yii;
use yii\db\ExpressionInterface;
use yii\helpers\StringHelper;

class LikeConditionBuilder extends \yii\db\conditions\LikeConditionBuilder
{
    /**
     * @var \simialbi\yii2\ews\QueryBuilder
     */
    protected $queryBuilder;

    /**
     * {@inheritDoc}
     *
     * Handles `like`, `not like`, `or like` and `or not like`. Values are always matched as substring.
     *
     * @return object|array
     * @throws \yii\base\InvalidConfigException|\yii\base\NotSupportedException
     */
    public function build(ExpressionInterface $expression, array &$params = []): object|array
    {
        /** @var \yii\db\conditions\LikeCondition $expression */
        $operator = $expression->getOperator();
        $isNot = str_contains($operator, 'NOT');

        $elements = [];
        foreach ((array)$expression->getValue() as $value) {
            $element = Yii::createObject([
                'class' => ContainsExpressionType::class,
                'ContainmentComparison' => ContainmentComparisonType::IGNORE_CASE_AND_NON_SPACING_CHARS,
                'ContainmentMode' => ContainmentModeType::SUBSTRING,
                'FieldURI' => $this->queryBuilder->buildFieldUri($expression->getColumn()),
                'Constant' => Yii::createObject([
                    'class' => ConstantValueType::class,
                    'Value' => $value
                ])
            ]);
            $elements[] = $isNot
                ? Yii::createObject(['class' => NotType::class, 'Contains' => $element])
                : $element;
        }

        if (count($elements) < 2) {
            return $elements[0] ?? [];
        }

        return $this->queryBuilder->buildCondition(
            array_merge([StringHelper::startsWith($operator, 'OR') ? 'or' : 'and'], $elements),
            $params
        );
    }
}
