<?php

namespace Larasend\Laravel;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;
use Symfony\Component\Mime\Part\AbstractMultipartPart;
use Symfony\Component\Mime\Part\AbstractPart;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\TextPart;

class LarasendTransport extends AbstractTransport
{
    public function __construct(private LarasendClient $client)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();

        if (! $original instanceof Message) {
            throw new TransportException('Larasend requires a structured email message.');
        }

        $email = MessageConverter::toEmail($original);
        $attachments = $email->getAttachments();
        $html = $email->getHtmlBody();

        if ($attachments !== [] && $html !== null) {
            // Symfony resolves filename-based CID references while preparing the MIME body.
            $html = $this->renderedHtml($email->getBody()) ?? $html;
        }

        $this->client->send([
            'from' => $this->stringAddress($email->getFrom()[0]),
            'to' => array_map($this->stringAddress(...), $email->getTo()),
            'cc' => array_map($this->stringAddress(...), $email->getCc()),
            'bcc' => array_map($this->stringAddress(...), $email->getBcc()),
            'reply_to' => $email->getReplyTo() ? $this->stringAddress($email->getReplyTo()[0]) : null,
            'subject' => $email->getSubject() ?? '',
            'html' => $html,
            'text' => $email->getTextBody(),
            'headers' => $this->customHeaders($email),
            ...($attachments === [] ? [] : ['attachments' => array_map($this->attachmentPayload(...), $attachments)]),
        ]);
    }

    public function __toString(): string
    {
        return 'larasend';
    }

    private function renderedHtml(AbstractPart $part): ?string
    {
        if ($part instanceof AbstractMultipartPart) {
            foreach ($part->getParts() as $child) {
                $html = $this->renderedHtml($child);

                if ($html !== null) {
                    return $html;
                }
            }
        }

        if ($part instanceof TextPart && ! $part instanceof DataPart && $part->getMediaSubtype() === 'html') {
            return $part->getBody();
        }

        return null;
    }

    /**
     * @return array{filename: string, content: string, content_type: string, content_id?: string}
     */
    private function attachmentPayload(DataPart $part): array
    {
        $headers = $part->getPreparedHeaders();
        $encoding = $headers->getHeaderBody('Content-Transfer-Encoding');
        $content = '';

        if ($encoding === 'base64') {
            foreach ($part->bodyToIterable() as $chunk) {
                $content .= str_replace(["\r", "\n"], '', $chunk);
            }
        } else {
            $content = base64_encode($part->getBody());
        }

        $attachment = [
            'filename' => $part->getFilename() ?? $part->getName() ?? 'attachment',
            'content' => $content,
            'content_type' => $part->getMediaType().'/'.$part->getMediaSubtype(),
        ];

        if ($headers->getHeaderBody('Content-Disposition') === 'inline') {
            $attachment['content_id'] = $part->getContentId();
        }

        return $attachment;
    }

    private function stringAddress(Address $address): string
    {
        return $address->getName()
            ? $address->getName().' <'.$address->getAddress().'>'
            : $address->getAddress();
    }

    /**
     * @return array<string, string>
     */
    private function customHeaders(Email $email): array
    {
        $reservedHeaders = [
            'bcc',
            'cc',
            'content-transfer-encoding',
            'content-type',
            'date',
            'from',
            'message-id',
            'mime-version',
            'reply-to',
            'sender',
            'subject',
            'to',
        ];

        return collect($email->getHeaders()->all())
            ->reject(fn ($header) => in_array(strtolower($header->getName()), $reservedHeaders, true))
            ->mapWithKeys(fn ($header) => [$header->getName() => $header->getBodyAsString()])
            ->all();
    }
}
