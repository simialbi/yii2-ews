<?php
/**
 * @package yii2-ews
 * @author Simon Karlen <simi.albi@gmail.com>
 */

namespace simialbi\yii2\ews\models;

use Yii;
use jamesiarmes\PhpEws\Type\TargetFolderIdType;
use jamesiarmes\PhpEws\Type\EmailAddressType;
use jamesiarmes\PhpEws\Type\DistinguishedFolderIdType;
use jamesiarmes\PhpEws\Enumeration\DistinguishedFolderIdNameType;
use jamesiarmes\PhpEws\Enumeration\CalendarItemUpdateOperationType;
use jamesiarmes\PhpEws\Enumeration\CalendarItemCreateOrDeleteOperationType;
use jamesiarmes\PhpEws\Enumeration\BodyTypeType;
use jamesiarmes\PhpEws\Enumeration\CalendarItemTypeType;
use jamesiarmes\PhpEws\Enumeration\LegacyFreeBusyType;
use jamesiarmes\PhpEws\Type\CalendarItemType;
use jamesiarmes\PhpEws\Type\RecurrenceType;
use Recurr\Rule;
use simialbi\yii2\ews\ActiveRecord;
use simialbi\yii2\ews\recurrence\transformers\ExchangeTransformer;
use yii\base\InvalidConfigException;
use yii\behaviors\AttributeTypecastBehavior;

/**
 * Class CalendarEvent
 * @package simialbi\yii2\ews\models
 *
 * @property string $id => \jamesiarmes\PhpEws\Type\ItemIdType:ItemId.Id
 * @property string $changeKey => \jamesiarmes\PhpEws\Type\ItemIdType:ItemId.ChangeKey
 * @property string $parentFolderId => \jamesiarmes\PhpEws\Type\FolderIdType:ParentFolderId.Id
 * @property string $parentFolderChangeKey => \jamesiarmes\PhpEws\Type\FolderIdType:ParentFolderId.ChangeKey
 * @property string|\DateTime|integer $start => Start
 * @property string|\DateTime|integer $end => End
 * @property string $subject => Subject
 * @property string $body => \jamesiarmes\PhpEws\Type\BodyType:Body._
 * @property string $format => \jamesiarmes\PhpEws\Type\BodyType:Body.BodyType
 * @property string $location => Location
 * @property string $teamsMeetingUrl join url of a Teams meeting. Setting it adds a join link to the body, sets the
 * location (if empty) and marks the event as Teams meeting.
 * @property string $type => CalendarItemType
 * @property string|\Recurr\Rule $recurrence => \jamesiarmes\PhpEws\Type\RecurrenceType:Recurrence
 * @property-read boolean $isRecurring => IsRecurring
 * @property boolean $isAllDay => IsAllDayEvent
 * @property boolean $isCancelled => IsCancelled
 * @property boolean $isOnline => IsOnlineMeeting
 * @property string $status => LegacyFreeBusyStatus
 * @property-read string|\DateTime|integer $createdAt => DateTimeCreated
 * @property-read string|\DateTime|integer $updatedAt => LastModifiedTime
 * @property Attachment[] $attachments => \jamesiarmes\PhpEws\ArrayType\ArrayOfAttachmentsType:Attachments.FileAttachment
 *
 * @property Contact $organizer => \jamesiarmes\PhpEws\Type\SingleRecipientType:Organizer
 * @property Attendee[] $requiredAttendees => \jamesiarmes\PhpEws\ArrayType\NonEmptyArrayOfAttendeesType:RequiredAttendees.Attendee
 * @property Attendee[] $optionalAttendees => \jamesiarmes\PhpEws\ArrayType\NonEmptyArrayOfAttendeesType:OptionalAttendees.Attendee
 * @property DeletedOccurrence[] $deletedOccurrences => \jamesiarmes\PhpEws\ArrayType\NonEmptyArrayOfDeletedOccurrencesType:DeletedOccurrences.DeletedOccurrence
 * @property ModifiedOccurrence[] $modifiedOccurrences => \jamesiarmes\PhpEws\ArrayType\NonEmptyArrayOfOccurrenceInfoType:ModifiedOccurrences.Occurrence
 */
class CalendarEvent extends ActiveRecord
{
    public const TEAMS_LOCATION = 'Microsoft Teams Meeting';

    /**
     * {@inheritDoc}
     */
    public static function modelName(): string
    {
        return CalendarItemType::class;
    }

    /**
     * {@inheritDoc}
     */
    public static function extendedProperties(): array
    {
        // This property makes Outlook show the "Join" button
        return ['teamsMeetingUrl' => 'SkypeTeamsMeetingUrl'];
    }

    /**
     * {@inheritDoc}
     */
    public function rules(): array
    {
        return [
            [['id', 'changeKey', 'parentFolderId', 'parentFolderChangeKey', 'subject', 'body', 'location'], 'string'],
            ['start', 'datetime', 'format' => 'yyyy-MM-dd HH:mm xxx', 'timestampAttribute' => 'start'],
            ['end', 'datetime', 'format' => 'yyyy-MM-dd HH:mm xxx', 'timestampAttribute' => 'end'],
            [['isRecurring', 'isAllDay', 'isCancelled', 'isOnline'], 'boolean'],
            ['type', 'in', 'range' => [
                CalendarItemTypeType::EXCEPTION,
                CalendarItemTypeType::OCCURRENCE,
                CalendarItemTypeType::RECURRING_MASTER,
                CalendarItemTypeType::SINGLE
            ]],
            ['format', 'in', 'range' => [
                BodyTypeType::HTML,
                BodyTypeType::TEXT
            ]],
            [
                ['organizer', 'requiredAttendees', 'optionalAttendees', 'deletedOccurrences', 'modifiedOccurrences'],
                'safe'
            ],
            [
                'status',
                'in',
                'range' => [
                    LegacyFreeBusyType::BUSY,
                    LegacyFreeBusyType::FREE,
                    LegacyFreeBusyType::NO_DATA,
                    LegacyFreeBusyType::OUT_OF_OFFICE,
                    LegacyFreeBusyType::TENTATIVE,
                    LegacyFreeBusyType::WORKING_ELSEWHERE
                ]
            ],

            ['recurrence', 'safe'],

            ['teamsMeetingUrl', 'url', 'validSchemes' => ['https']],

            ['status', 'default', 'value' => LegacyFreeBusyType::BUSY],
            ['format', 'default', 'value' => BodyTypeType::HTML]
        ];
    }

    /**
     * {@inheritDoc}
     * @throws InvalidConfigException
     */
    public function beforeSave($insert): bool
    {
        if (
            $this->isAttributeChanged('teamsMeetingUrl', false)
            || ($this->teamsMeetingUrl && $this->isAttributeChanged('body', false))
        ) {
            $this->applyTeamsMeeting($insert);
        }
        if ($this->isAttributeChanged('body', false)) {
            $this->markAttributeDirty('format');
        }

        return parent::beforeSave($insert);
    }

    /**
     * {@inheritDoc}
     */
    public function behaviors(): array
    {
        return [
            'typecast' => [
                'class' => AttributeTypecastBehavior::class,
                'typecastAfterSave' => false,
                'typecastAfterValidate' => false,
                'typecastBeforeSave' => false,
                'typecastAfterFind' => true,
                'attributeTypes' => [
                    'start' => [$this, 'typeCastDateTime'],
                    'end' => [$this, 'typeCastDateTime'],
                    'createdAt' => [$this, 'typeCastDateTime'],
                    'updatedAt' => [$this, 'typeCastDateTime'],
                    'recurrence' => function (string|RecurrenceType|null|array $value): ?Rule {
                        if (empty($value)) {
                            return null;
                        }

                        $transformer = new ExchangeTransformer();
                        return $transformer->transformRecurrenceFromEws(
                            $value,
                            $this->modifiedOccurrences ?? [],
                            $this->deletedOccurrences ?? []
                        );
                    }
                ]
            ]
        ];
    }

    /**
     * {@inheritDoc}
     */
    public static function uriPrefixes(): array
    {
        return ['calendar', 'item'];
    }

    /**
     * {@inheritDoc}
     */
    public static function distinguishedFolderId(): string
    {
        return DistinguishedFolderIdNameType::CALENDAR;
    }

    /**
     * {@inheritDoc}
     */
    public static function createRequestConfig(array $items, array $params): array
    {
        $folder = [
            'class' => DistinguishedFolderIdType::class,
            'Id' => static::distinguishedFolderId()
        ];
        if (!empty($params['mailbox'])) {
            $folder['Mailbox'] = Yii::createObject([
                'class' => EmailAddressType::class,
                'EmailAddress' => $params['mailbox']
            ]);
        }

        return array_merge(parent::createRequestConfig($items, $params), [
            'SendMeetingInvitations' => $params['send']
                ?? CalendarItemCreateOrDeleteOperationType::SEND_TO_ALL_AND_SAVE_COPY,
            'SavedItemFolderId' => Yii::createObject([
                'class' => TargetFolderIdType::class,
                'DistinguishedFolderId' => Yii::createObject($folder)
            ])
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public static function updateRequestConfig(): array
    {
        return [
            'SendMeetingInvitationsOrCancellations' => CalendarItemUpdateOperationType::SEND_ONLY_TO_CHANGED
        ];
    }

    /**
     * {@inheritDoc}
     */
    public static function deleteRequestConfig(string $id, string $changeKey): array
    {
        return array_merge(parent::deleteRequestConfig($id, $changeKey), [
            'SendMeetingCancellations' => CalendarItemCreateOrDeleteOperationType::SEND_TO_ALL_AND_SAVE_COPY
        ]);
    }

    /**
     * Keep body and location in sync with the Teams meeting url
     *
     * @param bool $insert
     *
     * @return void
     * @throws InvalidConfigException|\Exception
     */
    private function applyTeamsMeeting(bool $insert): void
    {
        $url = $this->teamsMeetingUrl;
        $oldUrl = $this->getOldAttribute('teamsMeetingUrl');
        $body = $this->body;

        // Search results don't contain the body, load it to not overwrite it
        if ($body === null && !$insert) {
            /** @var static $event */
            $event = static::find()->where(['id' => $this->id])->one();
            if ($event !== null) {
                $body = $event->body;
                $this->format = $event->format;
            }
        }
        $this->format = $this->format ?: BodyTypeType::HTML;
        $isHtml = $this->format === BodyTypeType::HTML;

        if ($oldUrl && $oldUrl !== $url) {
            $body = $isHtml
                ? preg_replace(
                    '#<p[^>]*>\s*<a[^>]*href="' . preg_quote(htmlspecialchars($oldUrl), '#') . '"[^>]*>.*?</a>\s*</p>#is',
                    '',
                    $body
                )
                : str_replace("\n\n" . $oldUrl, '', $body);
        }

        if ($url) {
            $needle = $isHtml ? htmlspecialchars($url) : $url;
            if (!str_contains($body, $needle)) {
                $link = $isHtml ? '<p><a href="' . $needle . '">Join the meeting</a></p>' : "\n\n" . $url;
                // Exchange returns whole HTML documents, so the link belongs inside the body tag
                $position = $isHtml ? strripos($body, '</body>') : false;
                $body = $position === false ? $body . $link : substr_replace($body, $link, $position, 0);
            }
            if (empty($this->location)) {
                $this->location = self::TEAMS_LOCATION;
            }
        } elseif ($this->location === self::TEAMS_LOCATION) {
            $this->location = '';
        }

        $this->body = $body;
    }
}
