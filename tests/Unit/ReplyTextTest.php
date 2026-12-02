<?php

use App\Services\Mail\ReplyText;

// Only the text the company wrote is kept: our application, quoted below a reply, would teach our own words to
// the model that classifies replies. Names and companies are made up.

$ours = "Madame, Monsieur,\nÉtudiant en BTS SIO, je vous propose ma candidature pour un stage.\nCordialement,\nLéo Martin";

it('cuts a French reply at the Gmail attribution line', function () use ($ours) {
    $text = "Bonjour Léo,\n\nMerci pour votre candidature, pouvez-vous nous appeler ?\n\nMarie\n\nLe mar. 13 oct. 2026 à 10:00, Léo Martin <leo.martin@exemple.test> a écrit :\n".$ours;

    expect(ReplyText::clean($text))->toBe("Bonjour Léo,\n\nMerci pour votre candidature, pouvez-vous nous appeler ?\n\nMarie");
});

it('cuts at an attribution line that Gmail wrapped in two', function () use ($ours) {
    $text = "Nous revenons vers vous la semaine prochaine.\n\nLe mar. 13 oct. 2026 à 10:00, Léo Martin <\nleo.martin@exemple.test> a écrit :\n\n".$ours;

    expect(ReplyText::clean($text))->toBe('Nous revenons vers vous la semaine prochaine.');
});

it('cuts at an attribution line written with a no-break space', function () use ($ours) {
    $text = "Merci, nous gardons votre CV.\nLe 13/10/2026 à 10:00, Léo Martin a écrit\u{00A0}:\n".$ours;

    expect(ReplyText::clean($text))->toBe('Merci, nous gardons votre CV.');
});

it('cuts an English reply at "On … wrote:"', function () use ($ours) {
    $text = "Hello Léo,\nThanks, we will get back to you.\n\nOn Tue, Oct 13, 2026 at 10:00 AM Léo Martin <leo.martin@exemple.test> wrote:\n".$ours;

    expect(ReplyText::clean($text))->toBe("Hello Léo,\nThanks, we will get back to you.");
});

it('cuts at the first quoted line', function () {
    $text = "Bien reçu, merci.\n\n> Madame, Monsieur,\n> Étudiant en BTS SIO";

    expect(ReplyText::clean($text))->toBe('Bien reçu, merci.');
});

it('cuts at the Outlook block, in French and in English', function (string $block) use ($ours) {
    $text = "Bonjour,\nLe poste est pourvu, désolés.\n\n".$block."\n".$ours;

    expect(ReplyText::clean($text))->toBe("Bonjour,\nLe poste est pourvu, désolés.");
})->with([
    'fr' => "De : Léo Martin <leo.martin@exemple.test>\nEnvoyé : mardi 13 octobre 2026 10:00\nÀ : rh@fictive-sarl.test\nObjet : Candidature stage",
    'en' => "From: Léo Martin <leo.martin@exemple.test>\nSent: Tuesday, October 13, 2026 10:00 AM\nTo: hr@fictive-sarl.test\nSubject: Internship",
    'separator' => "________________________________\nDe : Léo Martin\nEnvoyé : mardi 13 octobre 2026",
    'original message' => '-----Original Message-----',
    'message d\'origine' => "-----Message d'origine-----",
]);

it('keeps a line that only starts like an Outlook header', function () {
    $text = "De : notre côté, votre profil nous intéresse.\nPouvez-vous venir jeudi ?";

    expect(ReplyText::clean($text))->toBe($text);
});

it('gives an empty text when the whole email is quoted', function () use ($ours) {
    expect(ReplyText::clean("Le mar. 13 oct. 2026, Léo Martin <leo.martin@exemple.test> a écrit :\n".$ours))->toBe('')
        ->and(ReplyText::clean("> Madame, Monsieur,\n> Étudiant"))->toBe('')
        ->and(ReplyText::clean(" \r\n \r\n"))->toBe('');
});

it('normalises line endings and trims the text', function () {
    expect(ReplyText::clean("\r\n  Bonjour,\r\n\r\n\r\n\r\nÀ bientôt   \r\n"))->toBe("Bonjour,\n\nÀ bientôt");
});

it('cuts a very long reply to 10,000 characters', function () {
    $text = ReplyText::clean(str_repeat('é', ReplyText::MAX_CHARS + 500));

    expect(mb_strlen($text))->toBe(ReplyText::MAX_CHARS)
        ->and(ReplyText::MAX_CHARS)->toBe(10_000);
});

it('turns an HTML email into lines of text, quoted blocks marked', function () {
    $html = '<html><head><style>p { color: red; }</style></head><body><div>Bonjour&nbsp;L&eacute;o,</div>'
        ."\n  <p>Seriez-vous disponible <b>mardi</b> ?<br>Marie</p>"
        .'<blockquote type="cite">Madame, Monsieur, &lt;candidature&gt;</blockquote></body></html>';

    $text = ReplyText::fromHtml($html);

    expect($text)->toContain("Seriez-vous disponible mardi ?\nMarie")->not->toContain('color')
        ->and(ReplyText::clean($text))->toBe("Bonjour Léo,\nSeriez-vous disponible mardi ?\nMarie");
});

it('still reads an HTML email that holds invalid UTF-8', function () {
    $html = "<div>Merci pour votre candidature, nous revenons vers vous.</div><p>Caf\xE9 offert</p>";

    expect(ReplyText::fromHtml($html))->toContain('Merci pour votre candidature, nous revenons vers vous.');
});

it('keeps a line starting with "Le" right above a complete attribution line', function () use ($ours) {
    $text = "Le poste est pourvu.\nLe mar. 13 oct. 2026, Léo Fictif <leo@fictif.test> a écrit :\n$ours";

    expect(ReplyText::clean($text))->toBe('Le poste est pourvu.');
});
