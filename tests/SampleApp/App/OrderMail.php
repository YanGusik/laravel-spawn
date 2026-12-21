<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

use Illuminate\Mail\Mailable;

class OrderMail extends Mailable
{
    public function build(): self
    {
        return $this->subject('Your order')->html('<p>Thank you</p>');
    }
}
