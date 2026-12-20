const assert = require('node:assert/strict')
const {readFileSync} = require('node:fs')
const {test} = require('node:test')
const {pathToFileURL} = require('node:url')
const {runInNewContext} = require('node:vm')

const script = readFileSync(new URL('../../public/js/settings-server-users.js', pathToFileURL(__filename)), 'utf8')

// Reject HTML parsing so these tests fail if an alert reintroduces an HTML sink.
class Element {
    constructor(tagName) {
        this.tagName = tagName
        this.children = []
        this.dataset = {}
        this.style = {}
        this.attributes = {}
        this.classList = {remove() {}}
    }

    set innerHTML(value) {
        throw new Error('Unexpected HTML parsing: ' + value)
    }

    setAttribute(name, value) {
        this.attributes[name] = value
    }

    appendChild(child) {
        this.children.push(child)
    }

    replaceChildren(...children) {
        this.children = children
    }

    addEventListener() {}

    getElementsByTagName() {
        return []
    }
}

function loadPage(search = '') {
    const elements = new Map()
    const replacedUrls = []
    const context = {
        document: {
            getElementById(id) {
                if (!elements.has(id)) elements.set(id, new Element('div'))
                return elements.get(id)
            },
            createElement: tag => new Element(tag),
        },
        window: {
            location: {search, href: 'https://movary.example/settings/server/users' + search},
            history: {replaceState: (state, title, url) => replacedUrls.push(String(url))},
        },
        bootstrap: {Modal: class {}},
        URLSearchParams,
        URL,
    }
    runInNewContext(script, context)
    return {context, elements, replacedUrls}
}

function assertAlert(container, message, type) {
    assert.equal(container.children.length, 1)
    const alert = container.children[0]
    assert.equal(alert.tagName, 'div')
    assert.equal(alert.textContent, message)
    assert.equal(alert.className, 'alert alert-' + type + ' alert-dismissible')
    assert.equal(alert.attributes.role, 'alert')
    assert.equal(alert.children.length, 1)
    const button = alert.children[0]
    assert.equal(button.tagName, 'button')
    assert.equal(button.type, 'button')
    assert.equal(button.className, 'btn-close')
    assert.equal(button.dataset.bsDismiss, 'alert')
    assert.equal(button.attributes['aria-label'], 'Close')
}

for (const [parameter, prefix] of [
    ['userCreated', 'User was created: '],
    ['userUpdated', 'User was updated: '],
    ['userDeleted', 'User was deleted: '],
]) {
    for (const value of ['Alice & Bob', '<img src=x onerror="document.title=123">', '<svg onload="document.title=123">']) {
        test(parameter + ' renders as text: ' + value, () => {
            const {elements, replacedUrls} = loadPage('?' + parameter + '=' + encodeURIComponent(value))
            assertAlert(elements.get('userManagementAlerts'), prefix + value, 'success')
            assert.equal(new URL(replacedUrls[0]).searchParams.has(parameter), false)
        })
    }
}

test('server errors render as text and replace the previous alert', () => {
    const {context, elements} = loadPage()
    context.setUserModalAlertServerError()
    assertAlert(elements.get('userModalAlerts'), 'Server error, please try again.', 'danger')
    const message = '<img src=x onerror="document.title=123">'
    context.setUserModalAlertServerError(message)
    assertAlert(elements.get('userModalAlerts'), message, 'danger')
})

test('management alerts replace the previous notification', () => {
    const {context, elements} = loadPage('?userCreated=Alice')
    context.setUserManagementAlert('Updated', 'warning')
    assertAlert(elements.get('userManagementAlerts'), 'Updated', 'warning')
    assert.equal(elements.get('userManagementAlerts').style.textAlign, 'center')
})
