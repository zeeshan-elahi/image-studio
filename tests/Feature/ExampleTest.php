<?php

it('sends the home page to the generate page', function () {
	$response = $this->get('/');

	$response->assertRedirect('/generate');
});
