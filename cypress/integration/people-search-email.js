// specs/behaviors/people-search-email.md
//
// fixtures: teacher2 has the email slate+teacher2@example.org and student
// has slate+student@example.org; no name or username contains "@example"
//
// The site search is not covered here: the fixture tables lack the
// FULLTEXT indexes it queries, so /search fails for every term in this stack.

function searchPeople(q) {
    return cy.request({
        url: '/people',
        qs: { q, format: 'json' }
    }).its('body.data').then(people => people.map(person => person.Username));
}

describe('People search by email', () => {

    before(() => {
        cy.resetDatabase();
    });

    describe('as staff', () => {

        beforeEach(() => {
            cy.loginAs('teacher', 'teacher');
        });

        it('People search finds a person by part of an email address, once', () => {
            searchPeople('teacher2@example').should('deep.equal', ['teacher2']);
        });

        it('People search finds a person with the email: qualifier', () => {
            searchPeople('email:teacher2@example').should('deep.equal', ['teacher2']);
        });
    });

    describe('below staff', () => {

        beforeEach(() => {
            cy.loginAs('student', 'student');
        });

        it('People search does not match by email, even the user\'s own', () => {
            searchPeople('student@example').should('deep.equal', []);
            searchPeople('email:student@example').should('deep.equal', []);
            searchPeople('student').should('include', 'student');
        });
    });
});
