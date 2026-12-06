<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Student email domain
    |--------------------------------------------------------------------------
    |
    | A new student's email address is made from their matriculation number,
    | lowercased, at this domain, unless the administrator gives another one.
    | CB23120 becomes cb23120@adab.umpsa.edu.my. See App\Support\StudentEmail.
    |
    */

    'student_email_domain' => env('STUDENT_EMAIL_DOMAIN', 'adab.umpsa.edu.my'),

];
