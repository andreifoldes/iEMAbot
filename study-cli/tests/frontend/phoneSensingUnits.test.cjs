'use strict'
// The rules behind the editor's Phone sensing panel: which window a sensor gets when the researcher picks none, and how
// "the participant decides" is kept in the study's list of optional sensors.
const { test } = require('node:test')
const assert = require('node:assert')
const { ROOT } = require('./support/studyModel.cjs')
const path = require('path')
const units = require(path.join(ROOT, 'helpers/PhoneSensingUnits.ts'))
const { createInEditor } = require('./support/uiSession.cjs')

test('a sensor with no window of its own records the way it did before windows existed', () => {
	assert.strictEqual(units.effectiveWindow('light', ''), 'response')
	assert.strictEqual(units.effectiveWindow('accelerometer', ''), 'availability')
	assert.strictEqual(units.effectiveWindow('battery', ''), 'continuous')
	assert.strictEqual(units.effectiveWindow('light', 'nonsense'), 'response')
	assert.strictEqual(units.effectiveWindow('light', 'continuous'), 'continuous')
	assert.strictEqual(units.effectiveWindow('calls', 'response'), 'response')
})

test('continuous accelerometer at 20 Hz is about 1.7 million samples a day', () => {
	const perDay = units.continuousAccelerometerPerDay(20)
	assert.strictEqual(perDay.samples, 1728000)
	assert.ok(perDay.dbBytes > 0)
})

test('the participant-decides switch adds and removes a sensor from the optional list', async () => {
	const { _: body } = await createInEditor('Sensing', (study) => {
		study.phoneSensingBattery.set(true)
		study.phoneSensingWifi.set(true)
		units.setOptionalUnit(study.phoneSensingOptional, 'wifi', true)
		units.setOptionalUnit(study.phoneSensingOptional, 'wifi', true) // twice: still once
		units.setOptionalUnit(study.phoneSensingOptional, 'battery', true)
		units.setOptionalUnit(study.phoneSensingOptional, 'battery', false)
		assert.strictEqual(units.isOptionalUnit(study.phoneSensingOptional, 'wifi'), true)
		assert.strictEqual(units.isOptionalUnit(study.phoneSensingOptional, 'battery'), false)
		study.phoneSensingWindowWifi.set('availability')
	})
	assert.deepStrictEqual(body.phoneSensingOptional, ['wifi'])
	assert.strictEqual(body.phoneSensingWindowWifi, 'availability')
	assert.strictEqual(body.phoneSensingBattery, true)
})

test('a study that collects sensors is warned when it has no informed-consent text', () => {
	assert.strictEqual(units.consentTextMissing(true, ''), true)
	assert.strictEqual(units.consentTextMissing(true, '  \n'), true)
	assert.strictEqual(units.consentTextMissing(true, '<p></p>'), true, 'empty rich text is no text')
	assert.strictEqual(units.consentTextMissing(true, '<p>&nbsp;</p>'), true)
	assert.strictEqual(units.consentTextMissing(true, '<p>I agree.</p>'), false)
	assert.strictEqual(units.consentTextMissing(true, 'I agree.'), false)
	assert.strictEqual(units.consentTextMissing(false, ''), false, 'nothing is collected: no warning')
})
