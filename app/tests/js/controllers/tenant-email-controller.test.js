import '../../../assets/js/controllers/tenant-email-controller.js'

test('tenant email shows only the selected transport and preserves drafts when switching', () => {
    document.body.innerHTML = '<select><option>default</option><option>smtp</option><option>resend</option></select>' +
        '<div data-modes="smtp"><input value="mail.example.org"></div><div data-modes="sendgrid resend"></div>'
    const controller = new window.Controllers['tenant-email']()
    controller.modeTarget = document.querySelector('select')
    controller.fieldTargets = [...document.querySelectorAll('div')]
    const [smtp, api] = controller.fieldTargets
    controller.confirmationTarget = document.createElement('details')
    controller.connect()
    expect(controller.confirmationTarget.open).toBe(false)
    expect(smtp.hidden).toBe(true)
    expect(api.hidden).toBe(true)
    controller.modeTarget.value = 'resend'
    controller.changed()
    expect(controller.confirmationTarget.open).toBe(true)
    expect(smtp.hidden).toBe(true)
    expect(api.hidden).toBe(false)
    controller.modeTarget.value = 'smtp'
    controller.update()
    expect(smtp.hidden).toBe(false)
    expect(api.hidden).toBe(true)
    expect(smtp.querySelector('input').value).toBe('mail.example.org')
})
