<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

class Message extends Model
{
    use HasFactory;

    protected $fillable = [
        'group_id',
        'user_id',
        'body',
        'file_path',
        'file_name',
        'file_size',
    ];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'deleted_at' => 'datetime',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The people who deleted this message for themselves. Everyone else still sees it. */
    public function hiddenBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'message_hides');
    }

    /**
     * Deleted for everyone. The row stays, without its text or file, so the thread can say a message was here.
     * Not Eloquent's SoftDeletes on purpose: that would drop the row from every query, placeholder included.
     */
    public function isDeleted(): bool
    {
        return $this->deleted_at !== null;
    }

    /** What stands in for the text of a message deleted for everyone. */
    public function deletedLabel(?int $viewerId = null): string
    {
        return $viewerId !== null && $this->user_id === $viewerId
            ? 'You deleted this message'
            : 'This message was deleted';
    }

    /** One line for the group list: who, then what. */
    public function previewFor(int $viewerId): string
    {
        if ($this->isDeleted()) {
            return $this->deletedLabel($viewerId);
        }

        $who = $this->user_id === $viewerId ? 'You' : Str::before($this->user->name, ' ');

        return $who.': '.($this->body ?: ($this->isImage() ? 'Photo' : 'File'));
    }

    public function previewTime(): string
    {
        return $this->created_at->isToday()
            ? $this->created_at->diffForHumans(short: true)
            : $this->created_at->format('j M');
    }

    public function hasAttachment(): bool
    {
        return $this->file_path !== null;
    }

    /**
     * True when the attachment is an image the thread can render inline.
     *
     * Read from the stored path, which this application generated, rather than
     * the display name, which the uploader chose.
     */
    public function isImage(): bool
    {
        return in_array(
            strtolower(pathinfo((string) $this->file_path, PATHINFO_EXTENSION)),
            ['png', 'jpg', 'jpeg'],
            true,
        );
    }

    /**
     * The random component of the stored filename, used as an unguessable part
     * of the download URL.
     *
     * Membership is what actually authorises a download; this only stops the
     * URL being enumerable from a message id alone. Seeded rows predate the
     * random naming, so they fall back to the whole basename.
     */
    public function fileToken(): ?string
    {
        if ($this->file_path === null) {
            return null;
        }

        return pathinfo($this->file_path, PATHINFO_FILENAME);
    }

    /** Leaves out what this person deleted for themselves. */
    public function scopeVisibleTo(Builder $query, int $userId): Builder
    {
        return $query->whereDoesntHave('hiddenBy', fn (Builder $q) => $q->whereKey($userId));
    }

    public function scopeWithAttachment(Builder $query): Builder
    {
        return $query->whereNotNull('file_path');
    }
}
