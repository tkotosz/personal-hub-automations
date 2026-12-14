Feature: Delete a rule
  In order to get rid of a rule I no longer want
  As the owner
  I want to delete it for good

  Rules:
    - A deleted rule is gone for good (no restore); its runs not finished are cancelled, its runs
      stay for their 30 days.

  Scenario: A deleted rule's waiting run is cancelled
    Given the services publish "activities.activity.*"
    And the owner has the rule "Later":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - delay: 2d
      """
    And the event "activities.activity.imported" arrived with:
      """
      id: a1
      """
    When the owner deletes "Later"
    Then the rule "Later" is gone
    And the run is cancelled
    And the run ended: "Its rule was deleted."
