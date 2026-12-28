describe('Account lock', () => {

    const json = { Accept: 'application/json' };

    const request = (method, url, body) => cy.request({
        method,
        url,
        body,
        form: true,
        headers: json,
        failOnStatusCode: false,
    });

    const loginToLockedAccount = (password) => {
        cy.visit('/login', { failOnStatusCode: false });
        cy.get('.login-form').within(() => {
            cy.get('input[name="_LOGIN[username]"]').type('student');
            cy.get('input[name="_LOGIN[password]"]').type(`${password}{enter}`);
        });
    };

    // load sample database before tests
    before(() => {
        cy.resetDatabase();
    });

    it('Only administrators can see, lock, or unlock', () => {
        ['teacher', 'student'].forEach((username) => {
            cy.loginAs(username);

            request('GET', '/people/student/lock').its('status').should('eq', 403);
            request('POST', '/people/student/lock', { reason: 'Test' }).its('status').should('eq', 403);
            request('POST', '/people/student/lock/code').its('status').should('eq', 403);
            request('POST', '/people/student/unlock').its('status').should('eq', 403);
        });

        cy.clearCookies();
        request('POST', '/people/student/lock', { reason: 'Test' }).its('status').should('eq', 401);
    });

    it('A reason is required', () => {
        cy.loginAs('admin');

        request('POST', '/people/student/lock').its('status').should('eq', 400);
        request('GET', '/people/student/lock').its('body.data.locked').should('eq', false);
    });

    it('Locking ends the session the person is using', () => {
        cy.loginAs('student');
        request('GET', '/profile').its('status').should('eq', 200);

        cy.getCookies().then((studentCookies) => {
            cy.clearCookies();
            cy.loginAs('admin');

            cy.visit('/people/student');
            cy.contains('a', 'Account Lock').click();
            cy.get('input[name="reason"]').type('Unusual logins');
            cy.get('input[type="submit"][value="Lock Account"]').click();
            cy.contains('This account is now locked.');
            cy.contains('Unusual logins');

            cy.clearCookies();
            studentCookies.forEach(({ name, value }) => cy.setCookie(name, value));
            request('GET', '/profile').its('status').should('eq', 401);
        });
    });

    it('Any password leads to the locked screen', () => {
        ['student', 'not-the-password'].forEach((password) => {
            cy.clearCookies();
            loginToLockedAccount(password);

            cy.contains('This account is locked');
            cy.contains('See your advisor for a 6 digit code');
            cy.get('#account-unlock-form input[name="username"]').should('have.value', 'student');
        });
    });

    it('A wrong code is refused', () => {
        loginToLockedAccount('student');

        cy.get('#account-unlock-form').within(() => {
            // not a possible code, so it can never be right by chance
            cy.get('input[name="code"]').type('00000');
            cy.get('input[name="password"]').type('a-new-password');
            cy.get('input[name="passwordConfirm"]').type('a-new-password{enter}');
        });

        cy.get('.notify.error').should('be.visible');
        request('GET', '/profile').its('status').should('eq', 401);
    });

    it('Password recovery is unavailable', () => {
        cy.visit('/register/recover');
        cy.get('input[name="username"]').first().type('student{enter}');
        cy.contains('This account was locked');
    });

    it('An administrator unlocks it, and the password is unchanged', () => {
        cy.clearCookies();
        cy.loginAs('admin');

        cy.visit('/people/student/lock');
        cy.get('input[type="submit"][value="Unlock Without a Code"]').click();
        cy.contains('This account is unlocked.');

        cy.clearCookies();
        cy.loginAs('student');
        request('GET', '/profile').its('status').should('eq', 200);
    });
});
